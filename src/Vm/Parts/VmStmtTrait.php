<?php
/**
 * VmCompiler 碎片：语句编译碎片：块 / 各大语句 / 跳转修补 / include 发射。
 *
 * 本文件是 VmCompiler 主体（src/Vm/Compiler.php）按职责拆出的 trait 碎片之一，
 * 由主体文件顶部 require_once 加载。trait 与主体类同处一个类体，
 * 可直接访问主体的 private 属性/方法；拆分的只是源码组织，不影响行为。
 */

declare(strict_types=1);

trait VmStmtTrait
{

    // ========================================================================
    // 语句块
    // ========================================================================
    /**
     * 编译控制结构体：`{ ... }` 块体，或单语句无花括号体（`if (c) stmt;` /
     * `while (c) stmt;` / `for (...) stmt;` / `do stmt; while(...);`）。
     * 两种形态语义等价（单语句体即只有一个成员的块）。无花括号体按
     * 「括号/花括号深度 0 处的 ';'」收集——闭包体/数组内的 ';' 不是体终止符。
     * @param array<int,array<int,mixed>> $code
     */
    private function compileControlBody(Cursor $c, array &$code): void
    {
        if ($c->is('{')) {
            $c->next();
            $body = $c->untilMatchBrace();
            $this->compileBlock($body, $code);
            return;
        }
        $body = $this->collectBracelessBody($c);
        if ($this->trimWs($body) !== []) {
            $this->compileBlock($body, $code);
        }
    }

    /**
     * 收集无花括号控制体的 token 序列（到括号/花括号深度 0 的 ';' 为止，
     * 消费该 ';'）。闭包体 / 数组字面量 / 插值串花括号内的 ';' 均不终止。
     * @return array<int,mixed>
     */
    private function collectBracelessBody(Cursor $c): array
    {
        $out = [];
        $pd = 0; // () 与 [] 合计深度
        $bd = 0; // {} 深度（闭包体 / 插值串）
        while (!$c->eof()) {
            $t = $c->peek();
            if (is_string($t)) {
                if ($t === '(' || $t === '[') {
                    $pd++;
                } elseif ($t === ')' || $t === ']') {
                    $pd = max(0, $pd - 1);
                } elseif ($t === '{') {
                    $bd++;
                } elseif ($t === '}') {
                    $bd = max(0, $bd - 1);
                } elseif ($t === ';' && $pd === 0 && $bd === 0) {
                    $c->next();
                    break;
                }
                $out[] = $c->next();
                continue;
            }
            if (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $bd++;
            }
            $out[] = $c->next();
        }
        return $out;
    }

    /**
     * @param array<int,mixed> $block
     * @param array<int,array<int,mixed>> $code
     */
    private function compileBlock(array $block, array &$code): void
    {
        $stmts = StatementSplitter::split($block);
        foreach ($stmts as $stmt) {
            $this->compileStatement($stmt, $code);
        }
        // 末尾若没有返回，补一个 RET_VOID（顶层/函数都需要一个终止）
    }

    /**
     * @param array<int,mixed> $stmt
     * @param array<int,array<int,mixed>> $code
     */
    private function compileStatement(array $stmt, array &$code): void
    {
        // 每条语句边界清除 @ 抑制标志，防止跨语句/跨块串味
        // （如 if (@$a) { include 'x.php'; } 中 @ 只覆盖条件）
        $this->suppressInc = false;
        // 替代语法规范化：`if (c): ... endif;` → `if (c) { ... }`（含嵌套）。
        // 回退路径（EVAL_STMT/detokenize）仍用原始 $stmt——eval 需要合法 PHP，
        // 冒号体原样 detokenize 即合法。
        $origStmt = $stmt;
        $stmt = $this->normalizeAltSyntax($stmt);
        $c = new Cursor($stmt);
        $c->skipWs();
        $t = $c->peek();
        if ($t === null) {
            return;
        }
        // 语句级兜底（EVAL_STMT）：编译该语句途中抛 VmUnsupported 时，不整文件回退，
        // 而是把【整条语句的源码文本】压栈、发射 EVAL_STMT 交运行期 eval 执行。
        // 先记录发射进度标记，失败时截断半成品指令，保证字节码自洽。
        $mark = count($code);
        try {
            $this->compileStatementInner($stmt, $c, $code);
        } catch (VmUnsupported $e) {
            array_splice($code, $mark);
            // 截断区内登记的标签/跳转占位随之失效（该段已交 EVAL_STMT 原生执行，
            // VM 的 goto 无法跳进 eval 段）：清除之。指向被清除标签的活 goto
            // 随后在 resolveGotos 报「未定义」→ 整文件回退（原生语义正确）；
            // 截断区内的跳转占位一并清除（它已随所在语句原生执行）。
            foreach ($this->labelTab as $nm => $l) {
                if ($l['code'] >= $mark) {
                    unset($this->labelTab[$nm]);
                }
            }
            $kept = [];
            foreach ($this->pendingGotos as $g) {
                if ($g['code'] < $mark) {
                    $kept[] = $g;
                }
            }
            $this->pendingGotos = $kept;
            // 控制流逃逸守卫：return/yield/goto/break/continue/static/global 经
            // eval 兜底后语义会被静默破坏（eval 的 return 不从外层函数返回、
            // static 不跨调用持久也不与帧变量互通、break 出 eval 直接致命）。
            // 这类语句重抛 VmUnsupported，由壳层整文件回退到未 VM 化代码
            // （保留其它层混淆，输出正确、损失该文件的 VM 保护）。
            if ($this->hasControlEscape($origStmt)) {
                if (getenv('OBF_VM_DEBUG')) {
                    fwrite(STDERR, '[STMT_RETHROW:escape] ' . $e->getMessage() . ' :: ' . substr(str_replace("\n", ' ', $this->detokenize($origStmt)), 0, 2000) . "\n");
                }
                throw $e;
            }
            // 类作用域引用守卫：普通 VM 中 self:: / static:: / parent:: 经 eval 兜底
            // 必致命（eval 无类作用域）；但 CPV 真实类桩模式下方法在真实类对象上执行，
            // EVAL_STMT 桥接会把闭包绑定到该类真实作用域，故只需局部回退这一条语句。
            $scopedLocalEval = $this->preservedRealSymbols && $this->curClass !== '';
            if ($this->hasClassScopeRef($origStmt) && !$scopedLocalEval) {
                if (getenv('OBF_VM_DEBUG')) {
                    fwrite(STDERR, '[STMT_RETHROW:cls] ' . $e->getMessage() . ' :: ' . substr(str_replace("\n", ' ', $this->detokenize($origStmt)), 0, 2000) . "\n");
                }
                throw $e;
            }
            // VM 类名引用守卫：普通 VM 中同文件类只存在于字节码表，eval 访问即致命；
            // CPV 模式下这些类均有真实 PHP 桩，且下方 rewriteClassRefsForEval 会把
            // 短名补全为真实 FQCN，因此同样只需局部回退本条语句。
            if ($this->referencesVmClass($origStmt) && !$this->preservedRealSymbols) {
                if (getenv('OBF_VM_DEBUG')) {
                    fwrite(STDERR, '[STMT_RETHROW:vmcls] ' . $e->getMessage() . ' :: ' . substr(str_replace("\n", ' ', $this->detokenize($origStmt)), 0, 2000) . "\n");
                }
                throw $e;
            }
            // 文件级回退标记：语句级 eval 亦不安全的构造（如引用返回方法调用），
            // 重抛由壳层整文件回退到未 VM 化代码。
            if ($e->fileFallback) {
                if (getenv('OBF_VM_DEBUG')) {
                    fwrite(STDERR, '[STMT_RETHROW:file] ' . $e->getMessage() . ' :: ' . substr(str_replace("\n", ' ', $this->detokenize($origStmt)), 0, 2000) . "\n");
                }
                throw $e;
            }
            if (getenv('OBF_VM_DEBUG')) {
                fwrite(STDERR, "[EVAL_FALLBACK] " . $e->getMessage() . " :: " . substr(str_replace("\n", ' ', $this->detokenize($origStmt)), 0, 2000) . "\n");
            }
            // 类引用 FQCN 化：兜底 eval 运行在【全局命名空间】（解释器闭包作用域），
            // 语句文本里的 use 导入短名 / 改名类短名都解析不到——运行期原生
            // "Class X not found"。把类位引用（X:: / new X / instanceof X / 类型提示位）
            // 按编译期同一套规则（useMap + 当前命名空间）补全为 \FQCN，eval 即可经
            // 自动加载命中原文件（class_alias 回挂原名）。本文件声明的 VM 类仍不可
            // eval（上方 referencesVmClass 已守卫重抛）。
            // 栈契约（自栈底向栈顶）：[类作用域 FQCN 或 null, 语句源码串]。
            // EVAL_STMT 先弹源码串、再弹作用域串，无需新增操作数或改动指令签名表。
            $code[] = [VmOp::PUSH_C, $this->curEvalScopeClass];
            $evalBody = $this->detokenize($this->rewriteClassRefsForEval($origStmt));
            // 保留原语句的命名空间与 use / use function / use const 导入上下文：
            // eval 代码字符串允许以 namespace X { ... } 作为首个语句执行，块内仍是
            // 同一局部作用域（帧变量与 $this 绑定不受影响），非限定函数调用与类型
            // 引用不再因 eval 落在全局命名空间而错位。
            if ($this->curNs !== '' || $this->curEvalUses !== []) {
                $nsHead = $this->curNs !== '' ? 'namespace ' . $this->curNs : 'namespace';
                $evalBody = $nsHead . " {\n" . implode("\n", $this->curEvalUses) . "\n" . $evalBody . "\n}\n";
            }
            $code[] = [VmOp::PUSH_C, $evalBody];
            $code[] = [VmOp::EVAL_STMT];
        }
    }

    /**
     * VM 类名引用判定：语句含预扫描登记的类/trait/接口名时为 true。
     * 与 hasClassScopeRef 同一目的：这类语句的 EVAL 兜退必致命，须整文件回退。
     * @param array<int,mixed> $stmt
     */
    private function referencesVmClass(array $stmt): bool
    {
        if ($this->vmClassNames === []) {
            return false;
        }
        foreach ($stmt as $t) {
            if (is_array($t) && $t[0] === T_STRING && isset($this->vmClassNames[$t[1]])) {
                return true;
            }
        }
        return false;
    }

    /**
     * 类作用域引用判定：语句含 self:: / static:: / parent:: 时为 true。
     * 这类语句一旦走 EVAL_STMT 兜退必致命（eval 无类作用域），必须整文件回退。
     * @param array<int,mixed> $stmt
     */
    private function hasClassScopeRef(array $stmt): bool
    {
        $n = count($stmt);
        for ($i = 0; $i < $n; $i++) {
            $t = $stmt[$i];
            if (!is_array($t) || $t[0] !== T_STRING) {
                continue;
            }
            $low = strtolower($t[1]);
            if ($low !== 'self' && $low !== 'static' && $low !== 'parent') {
                continue;
            }
            // 向后跳过空白/注释，下一个有效 token 须为 T_DOUBLE_COLON
            for ($j = $i + 1; $j < $n; $j++) {
                $tk = $stmt[$j];
                if (is_array($tk) && in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (is_array($tk) && $tk[0] === T_DOUBLE_COLON) {
                    return true;
                }
                break;
            }
        }
        return false;
    }

    /**
     * EVAL_STMT 兜底文本的类引用 FQCN 化。
     *
     * 兜底 eval 运行在全局命名空间（解释器闭包作用域），语句文本里的 use 导入短名、
     * 跨文件改名类短名（如 _fda72ccfe）在该作用域都解析不到 → 运行期原生
     * "Class X not found"。此处把【类位】的名字按编译期同款规则（resolveClassRef：
     * useMap / curNs）补全为 \FQCN 再交 eval：useMap 命中的 FQN 经工程 classmap
     * 自动加载回到原文件（class_alias 回挂原名），语义与 VM 内执行一致。
     *
     * 类位判定（保守，避免误伤函数名/常量名）：
     *   X::  /  new X  /  instanceof X  /  extends X  /  implements X  /
     *   catch(X  /  类型提示位（前为 ( , | & 且后为 $var）/  联合类型位（后为 | &）。
     *
     * @param array<int,mixed> $stmt
     * @return array<int,mixed>
     */
    private function rewriteClassRefsForEval(array $stmt): array
    {
        $n = count($stmt);
        $sig = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $stmt[$i];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $sig[] = $i;
        }
        $m = count($sig);
        if ($m === 0) {
            return $stmt;
        }
        $isSep = static function ($t): bool {
            if (!is_array($t)) {
                return $t === '|';
            }
            // '|' 在 PHP 词法里是单字符字符串 token（不存在 T_BITWISE_OR 常量），由上方
            // !is_array 分支覆盖；此处只收 & 的两个 8.1+ 变体。
            return in_array($t[0], [
                T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
                T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
            ], true);
        };
        $isNameTok = static function ($t): bool {
            return is_array($t) && in_array($t[0], [T_STRING, T_NS_SEPARATOR], true);
        };
        $out = $stmt;
        $k = 0;
        while ($k < $m) {
            $i = $sig[$k];
            $t = $stmt[$i];
            $start = null;
            if (is_array($t) && $t[0] === T_STRING) {
                // 向前吞前导 \（仅当更前不是名字成分，如 new \Foo\Bar）
                $start = $k;
                if ($k - 1 >= 0 && $this->tokIs($stmt[$sig[$k - 1]], T_NS_SEPARATOR)) {
                    $pp = $k - 2 < 0 ? null : $stmt[$sig[$k - 2]];
                    if ($pp === null || !$isNameTok($pp)) {
                        $start = $k - 1;
                    }
                }
            } elseif ($this->tokIs($t, T_NS_SEPARATOR)
                && ($k + 1 < $m) && $this->tokIs($stmt[$sig[$k + 1]], T_STRING)
                && ($k - 1 < 0 || !$isNameTok($stmt[$sig[$k - 1]]))) {
                $start = $k;
            }
            if ($start === null) {
                $k++;
                continue;
            }
            // 向后吞名字成分
            $end = $start;
            while ($end + 1 < $m && $isNameTok($stmt[$sig[$end + 1]])) {
                $end++;
            }
            $prev = $start - 1 >= 0 ? $stmt[$sig[$start - 1]] : null;
            $next = $end + 1 < $m ? $stmt[$sig[$end + 1]] : null;
            $isClassPos = false;
            if ($next !== null && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                $isClassPos = true;
            } elseif ($prev !== null && is_array($prev)
                && in_array($prev[0], [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_CATCH], true)) {
                $isClassPos = true;
            } elseif ($next !== null && is_array($next) && $next[0] === T_VARIABLE
                && $prev !== null
                    && ((is_array($prev) && in_array($prev[0], [
                        T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
                        T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
                    ], true))
                    || $prev === '(' || $prev === ',' || $prev === '|')) {
                // 类型提示位：X $var（前为 ( , | &）
                $isClassPos = true;
            } elseif ($next !== null && $isSep($next)
                && $prev !== null
                    && ((is_array($prev) && in_array($prev[0], [
                        T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
                        T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
                    ], true))
                    || $prev === '(' || $prev === ',' || $prev === '|'
                    || $prev === '=' || (is_array($prev) && $prev[0] === T_DOUBLE_ARROW))) {
                // 联合类型位：A|B / A&B 里的 A
                $isClassPos = true;
            }
            if ($isClassPos) {
                $name = '';
                for ($j = $start; $j <= $end; $j++) {
                    $name .= is_array($stmt[$sig[$j]]) ? $stmt[$sig[$j]][1] : $stmt[$sig[$j]];
                }
                $bare = ltrim($name, '\\');
                if ($this->preservedRealSymbols && strpos($bare, '\\') === false && isset($this->preservedClassMap[$bare])) {
                    $resolved = $this->preservedClassMap[$bare];
                } else {
                    $resolved = $this->resolveClassRef($name);
                }
                // 只改写「解析结果与原文不同」的引用；原样可解析的全局名（如原生
                // Exception / 用户全局类）不动，避免误伤。
                if ($resolved !== $name) {
                    $first = $out[$sig[$start]];
                    $out[$sig[$start]] = is_array($first)
                        ? [$first[0], '\\' . ltrim($resolved, '\\'), $first[2] ?? 0]
                        : '\\' . ltrim($resolved, '\\');
                    for ($j = $start + 1; $j <= $end; $j++) {
                        $rest = $out[$sig[$j]];
                        if (is_array($rest)) {
                            $out[$sig[$j]] = [$rest[0], '', $rest[2] ?? 0];
                        } else {
                            $out[$sig[$j]] = '';
                        }
                    }
                }
            }
            $k = $end + 1;
        }
        return $out;
    }

    /** token 是否为指定 token 类型 */
    private function tokIs($t, int $type): bool
    {
        return is_array($t) && $t[0] === $type;
    }

    /**
     * 控制流逃逸判定：语句将走 EVAL_STMT 兜底时，检查其是否含「经 eval 后
     * 语义被破坏」的构造。EVAL_STMT 运行期模板虽做了「帧变量→局部变量提取
     * →eval→快照 diff 写回帧」的变量桥接，但以下构造的目标在语句之外，
     * 桥接管不到：
     *   - return / yield / yield from：eval 的返回/产出只作用于 eval 自身，
     *     外层函数静默返回 null、生成器收不到产出（实测 try+return 即此坑）；
     *   - goto：标签在文件别处，eval 内执行直接致命；
     *   - break / continue N：层数超过语句内循环开数（或语句内无循环）时，
     *     目标在语句之外，"Cannot break/continue N level(s)" 致命；
     *   - static $var：静态变量绑定在解释器闭包作用域而非 VM 帧，跨调用
     *     不持久、不与帧变量互通（实测计数器恒输出初值）；
     *   - global：eval 内的引用别名只作用于解释器闭包，VM 帧侧拿到的是
     *     值拷贝，写回丢失。
     * 命中即重抛 VmUnsupported，由壳层整文件回退（保留其它层混淆）。
     *
     * 扫描跳过嵌套闭包/匿名类的方法体——其中的 return 等属于它们自己的
     * 作用域，经 eval 定义后语义正确，不算逃逸。
     *
     * @param array<int,mixed> $tokens
     */
    private function hasControlEscape(array $tokens): bool
    {
        $n = count($tokens);
        // 第一遍：标出闭包/匿名类体区间（[体开 '{', 体闭 '}']，含端点）
        $skip = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_FUNCTION) {
                $nx = Parser::nextSignificant($tokens, $i);
                // 匿名闭包：function 后紧跟 '('（命名函数声明不可能嵌在语句里）
                if ($nx >= 0 && !is_array($tokens[$nx]) && $tokens[$nx] === '(') {
                    $body = $this->findBodyOpen($tokens, $nx);
                    if ($body >= 0) {
                        $end = $this->findBodyEnd($tokens, $body);
                        $skip[] = [$body, $end];
                        $i = $end; // 体内部件（含嵌套闭包）一并跳过
                    }
                }
                continue;
            }
            if ($t[0] === T_CLASS) {
                $pv = Parser::prevSignificant($tokens, $i);
                // 匿名类：new class（Foo::class 的前驱是 T_DOUBLE_COLON，不命中）
                if ($pv >= 0 && is_array($tokens[$pv]) && $tokens[$pv][0] === T_NEW) {
                    $body = $this->findBodyOpen($tokens, $i);
                    if ($body >= 0) {
                        $end = $this->findBodyEnd($tokens, $body);
                        $skip[] = [$body, $end];
                        $i = $end;
                    }
                }
                continue;
            }
        }
        // 第二遍：扫描闭包体之外的逃逸构造
        $loops = 0; // 语句内（闭包体外）已出现的循环/switch 开数
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            // goto 即使在闭包体内也不可经 eval 兜退（eval 的闭包里 goto 目标
            // 标签不在同一作用域——VM 标签是编译期概念，原生标签在 eval 段），
            // 故先于闭包体跳过区间判定
            if (is_array($t) && $t[0] === T_GOTO) {
                return true;
            }
            foreach ($skip as $rng) {
                if ($i >= $rng[0] && $i <= $rng[1]) {
                    continue 2;
                }
            }
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }
            switch ($t[0]) {
                case T_RETURN:
                case T_YIELD:
                case T_YIELD_FROM:
                case T_GOTO:
                case T_GLOBAL:
                    return true;
                case T_STATIC:
                    // 仅 static 声明（static $var = ...）危险；
                    // static:: / static 闭包 / static fn 均不是声明
                    $nx = Parser::nextSignificant($tokens, $i);
                    if ($nx >= 0 && is_array($tokens[$nx]) && $tokens[$nx][0] === T_VARIABLE) {
                        return true;
                    }
                    break;
                case T_BREAK:
                case T_CONTINUE:
                    // break/continue 的目标通常是语句内循环；仅当层数超过
                    // 语句内循环开数（或无循环可跳）时目标才在语句之外
                    $level = 1;
                    $nx = Parser::nextSignificant($tokens, $i);
                    if ($nx >= 0 && is_array($tokens[$nx]) && $tokens[$nx][0] === T_LNUMBER) {
                        $level = max(1, (int) str_replace('_', '', (string) $tokens[$nx][1]));
                    }
                    if ($level > $loops) {
                        return true;
                    }
                    break;
                case T_WHILE:
                case T_FOR:
                case T_FOREACH:
                case T_DO:
                case T_SWITCH:
                    $loops++;
                    break;
            }
        }
        return false;
    }

    /**
     * 从 $fromIdx 起找函数体/类体的开 '{'：先越过参数/继承链的圆括号深度，
     * 再取括号深度 0 处的第一个 '{'。遇深度 0 的 ';' 即止（无函数体）。
     * 插值串的 T_CURLY_OPEN 是数组 token（文本虽为 '{'），不会误配。
     *
     * @param array<int,mixed> $tokens
     */
    private function findBodyOpen(array $tokens, int $fromIdx): int
    {
        $n = count($tokens);
        $pd = 0;
        for ($i = $fromIdx; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t)) {
                continue; // 字符串/注释/heredoc 内不可能有裸括号
            }
            if ($t === '(' || $t === '[') {
                $pd++;
            } elseif ($t === ')' || $t === ']') {
                if ($pd > 0) {
                    $pd--;
                }
            } elseif ($t === ';') {
                if ($pd === 0) {
                    return -1;
                }
            } elseif ($t === '{' && $pd === 0) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * 从体开 '{'（$openIdx）找配对的体闭 '}'。
     * 插值花括号深度不对称："{$expr}" 的起始是数组 token T_CURLY_OPEN
     * （文本 '{'），闭合却是裸字符 '}'——只数字符花括号会把插值闭合
     * 误判为体结束，必须把 T_CURLY_OPEN/T_DOLLAR_OPEN_CURLY_BRACES
     * 一并计入深度（与 Cursor::untilMatchBrace 等同理）。
     *
     * @param array<int,mixed> $tokens
     */
    private function findBodyEnd(array $tokens, int $openIdx): int
    {
        $n = count($tokens);
        $depth = 1;
        for ($i = $openIdx + 1; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t)) {
                if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                }
                continue;
            }
            if ($t === '{') {
                $depth++;
            } elseif ($t === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return $n - 1; // 未闭合：保守跳到末尾（整个语句都在跳过区内）
    }

    /**
     * compileStatement 的原分发逻辑（抽出以便外层统一兜底）。
     * @param array<int,mixed> $stmt
     * @param array<int,array<int,mixed>> $code
     */
    private function compileStatementInner(array $stmt, Cursor $c, array &$code): void
    {
        $t = $c->peek();
        // 标签语句（`name:` 起始，后随该标签处的语句）：编译前登记标签位置
        // 与所处 loop/switch 上下文链（goto 目标校验用）。标签本体不发射指令，
        // 绑定位置 = 其后语句的首指令下标。
        $ln = $this->labelName($stmt);
        if ($ln !== null) {
            if (isset($this->labelTab[$ln])) {
                // 原生：Label 'x' already defined（parse 期致命）
                throw VmUnsupported::fileLevel("Label '{$ln}' already defined");
            }
            $this->labelTab[$ln] = ['code' => count($code), 'chain' => $this->ctxChain()];
            $rest = $this->stripLabelPrefix($stmt);
            if ($this->trimWs($rest) !== []) {
                // 剩余部分递归走语句编译（失败则 EVAL_STMT 兜退，标签位置不变）
                $this->compileStatement($rest, $code);
            }
            return;
        }
        // 块级具名函数声明（如 `if (!function_exists('f')) { function f(...) {...} }`
        // 守卫内的声明）：编译进 VM 函数表即可，调用点经 funcNames 走 VM CALL 并支持
        // 引用传参；运行期无需重复 eval 声明（那样函数不在 VM 表内且丢失引用参数规格）。
        if (is_array($t) && $t[0] === T_FUNCTION) {
            // 定位第一个非空白/注释 token 下标（跳过前导空白）
            $sIdx = 0;
            foreach ($stmt as $si => $stok) {
                if (is_array($stok) && in_array($stok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $sIdx = $si + 1; continue; }
                $sIdx = $si;
                break;
            }
            $fnSlice = $this->namedFunctionSliceAt($stmt, $sIdx);
            if ($fnSlice !== null) {
                $savedScopeId = $this->curScopeId;
                $savedStatic = $this->curStatic;
                $savedRetRef = $this->curReturnsRef;
                $savedSegSel = $this->curSegSel;
                $savedTryStack = $this->tryStack;
                $savedInFinally = $this->inFinally;
                $this->compileFunction($fnSlice);
                $this->curScopeId = $savedScopeId;
                $this->curStatic = $savedStatic;
                $this->curReturnsRef = $savedRetRef;
                $this->tryStack = $savedTryStack;
                $this->inFinally = $savedInFinally;
                $this->bindSeg($savedSegSel);
                return;
            }
        }
        // 裸块语句 `{ ... }`：PHP 里它只是语句分组，不引入新作用域（变量照旧落到
        // 同一帧）。logic 层的临时变量缠结与 state machine 的转移块都会生成这种
        // 形状，不认就整段退成 EVAL_STMT：轻则丢掉这一段的 VM 保护，重则（当块内
        // 调用本文件生成的 VM 函数时）运行期 "undefined function"。
        if (is_string($t) && $t === '{') {
            $c->next();
            $inner = $c->untilMatchBrace(); // 连同收尾的 '}' 一并消费
            $this->compileBlock($this->trimWs($inner), $code);
            return;
        }
        if (is_array($t) && $t[0] === T_ECHO) {
            $c->next();
            $this->compileEcho($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_RETURN) {
            $c->next();
            // 处于 try/finally 保护区（且当前不在 finally 块体内）时，return 必须延后：
            // 先存返回值/置控制标志，再跳到 finally 收尾（finally 的 EX_FINALLY_END 才真正返回）。
            // 注意：只有【最内层 try 确有 finally】才需要延后——若无 finally（仅 catch），
            // 正常 return 即可，catch 仅在异常时进入、不会拦截正常返回；否则延后回退的 JMP
            // 因无 finally 可回填而变为 JMP 0 落空，控制流会直接掉进 catch 处理器、破坏返回值。
            $topTry = count($this->tryStack) - 1;
            $deferred = ($topTry >= 0 && !$this->inFinally
                && ($this->tryStack[$topTry]['hasFinally'] ?? false));
            if ($c->is(';') || $c->eof() || $this->nextIsBlockEnd($stmt)) {
                if ($deferred) {
                    $code[] = [VmOp::PUSH_C, 2];
                    $code[] = [VmOp::POP_V, "\x01ctl"];
                    $this->emitJumpToFinally($code);
                } else {
                    $code[] = [VmOp::RET_VOID];
                }
                return;
            }
            $expr = $c->untilTerminator(';');
            if ($deferred) {
                $this->compileReturnExprOrLocalEval($expr, $code);
                $code[] = [VmOp::POP_V, "\x01retv"];
                $code[] = [VmOp::PUSH_C, 1];
                $code[] = [VmOp::POP_V, "\x01ctl"];
                $this->emitJumpToFinally($code);
            } else {
                // 引用返回函数（function &g()）：return 前把返回目标绑到
                // 桥接槽 "\x01rr"（CALL_RR 调用后据此把目标引用绑到调用方
                // 帧槽——PHP: $r=&g() 后 $r=9 改的是 g 内的 $s）。
                // 目标限「简单变量 / 变量+下标属性链」，其余形态抛
                // VmUnsupported 由语句级回退保底（值返回降级）。
                if ($this->curReturnsRef) {
                    $this->emitReturnRefBridge($expr, $code);
                }
                $this->compileReturnExprOrLocalEval($expr, $code);
                $code[] = [VmOp::RET];
            }
            return;
        }
        if (is_array($t) && $t[0] === T_IF) {
            $this->compileIf($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_WHILE) {
            $this->compileWhile($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_FOR) {
            $this->compileFor($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_FOREACH) {
            $this->compileForeach($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_SWITCH) {
            $this->compileSwitch($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_DO) {
            $this->compileDoWhile($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_TRY) {
            $this->compileTry($c, $code);
            return;
        }
        if (is_array($t) && in_array($t[0], [T_BREAK, T_CONTINUE], true)) {
            $c->next();
            $this->applyLoopJump($t[0] === T_BREAK ? 'break' : 'continue', $code, $c);
            return;
        }
        if (is_array($t) && $t[0] === T_GOTO) {
            $c->next();
            if (!$c->is(T_STRING)) {
                // 原生即 parse error（goto 目标必须是字面标签名）
                throw new VmUnsupported('VM 不支持的词法：T_GOTO');
            }
            $name = $c->expectText(T_STRING);
            if ($c->is(';')) {
                $c->next();
            }
            if ($this->inFinally) {
                // 原生：jump out of a finally block is disallowed
                throw VmUnsupported::fileLevel('goto 跳出 finally 块（已回退）');
            }
            // 目标指令下标待标签编译后确定：发占位 JMP，作用域收尾统一回填
            $idx = count($code);
            $code[] = [VmOp::JMP, 0];
            $this->pendingGotos[] = ['code' => $idx, 'name' => $name, 'chain' => $this->ctxChain()];
            return;
        }
        if (is_array($t) && $t[0] === T_UNSET) {
            $c->next();
            $this->compileUnset($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_GLOBAL) {
            $c->next();
            $this->compileGlobal($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_STATIC) {
            // 函数/方法内的 `static $x = expr;` 静态局部变量声明（仅在函数作用域内处理；
            // 顶层 static 或 static function/fn 闭包不在此列，继续走常规链→EVAL_STMT 兜底）。
            $nx = Parser::nextSignificant($stmt, $c->pos());
            if ($this->curScopeId !== '' && $nx >= 0 && is_array($stmt[$nx]) && $stmt[$nx][0] === T_VARIABLE) {
                $this->compileStaticLocal($c, $code);
                return;
            }
        }
        if (is_array($t) && $t[0] === T_CONST) {
            $this->compileConst($stmt, $code);
            return;
        }
        if (in_array($t[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            // 语句级 include（非赋值右值）：发射包含逻辑后丢弃返回值
            $c->next();
            $this->emitInclude($t[0], $c, $code);
            // 路径表达式必须完整消费，禁止残余 token 被静默丢弃（旧实现曾把
            // `require __DIR__ . '/a.php'` 截成只 include __DIR__）
            $c->skipWs();
            if (!$c->is(';') && !$c->eof() && !$this->nextIsBlockEnd($stmt)) {
                throw new VmUnsupported('VM include 语句存在未消费的残余 token（已回退）');
            }
            $code[] = [VmOp::DROP];
            return;
        }
        if (is_array($t) && $t[0] === T_EXIT) {
            $c->next();
            $this->compileExit($c, $code);
            return;
        }
        if (is_array($t) && $t[0] === T_PRINT) {
            $c->next();
            $expr = $c->untilTerminator(';');
            $this->compileExpr($expr, $code);
            $code[] = [VmOp::PRINT_];
            $code[] = [VmOp::DROP];
            return;
        }
        if (is_array($t) && $t[0] === T_THROW) {
            $c->next();
            $expr = $c->untilTerminator(';');
            $this->compileExpr($expr, $code);
            $code[] = [VmOp::THROW];
            return;
        }
        // 赋值语句 / 表达式语句
        $this->compileExprOrAssign($stmt, $code);
    }

    /**
     * 预扫描函数/方法体，登记全部静态局部变量（static $x / static $x = expr），
     * 并在函数入口处预绑定共享帧槽位（GLOBAL_REF）。
     *
     * 必要性（根因）：VM 原实现在「编译到 static 声明处」才登记 $this->curStatic
     * 并发射 GLOBAL_REF 绑定。但 GOTO 控制流混淆会把函数体改写成交错的状态机，
     * 使 `$x++` 等使用点出现在 `static $x` 声明之前（PHP 原生允许通过静态局部变量
     * 提升在声明前使用，保真必须一致）。若等到声明点才登记，使用点会被编译为普通
     * 局部槽位，造成「每次调用重置」的错误语义（表现为计数器恒为 0）。
     *
     * 此预扫描保证：无论声明顺序如何，读写/自增都路由到同一持久共享槽位。它只登记
     * 当前函数作用域内的 static 声明——嵌套 function/class/trait/interface/fn 体内的
     * static 由各自的编译作用域处理，此处整体跳过其函数体。
     *
     * @param array<int,mixed> $body
     * @param array<int,array<int,mixed>> $code
     */
    private function emitStaticPreamble(array $body, array &$code): void
    {
        if ($this->curScopeId === '') {
            return;
        }
        $n = count($body);
        $i = 0;
        $skipDepth = 0;   // >0：位于嵌套 function/class 等定义体内，跳过
        $stmtStart = true; // 当前是否处于「语句起始」位置（static 须为语句首关键字）
        while ($i < $n) {
            $t = $body[$i];
            $isArr = is_array($t);
            if ($skipDepth > 0) {
                if ($t === '{') {
                    $skipDepth++;
                } elseif ($t === '}') {
                    $skipDepth--;
                }
                $i++;
                continue;
            }
            if ($isArr) {
                $tk = $t[0];
                if ($tk === T_WHITESPACE || $tk === T_COMMENT || $tk === T_DOC_COMMENT) {
                    $i++;
                    continue;
                }
                if ($tk === ';' || $tk === '{' || $tk === '}' || $tk === ':') {
                    $stmtStart = true;
                    $i++;
                    continue;
                }
                if ($tk === T_STATIC && $stmtStart) {
                    // 仅处理 simple 变量形式（与 compileStaticLocal 一致：下个有效 token 为 T_VARIABLE）
                    $j = $i + 1;
                    while ($j < $n && is_array($body[$j]) && in_array($body[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $j++;
                    }
                    if ($j < $n && is_array($body[$j]) && $body[$j][0] === T_VARIABLE) {
                        $var = $body[$j][1];
                        if (!isset($this->curStatic[$var])) {
                            $mangled = $this->staticLocalName($this->curScopeId, $var);
                            $this->curStatic[$var] = $mangled;
                            // 探测是否存在默认值（= expr）
                            $k = $j + 1;
                            while ($k < $n && is_array($body[$k]) && in_array($body[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                                $k++;
                            }
                            $hasDefault = ($k < $n && $body[$k] === '=');
                            // 函数入口预绑定共享帧槽位（值槽 + 初始化守卫槽）
                            $code[] = [VmOp::GLOBAL_REF, $mangled];
                            if ($hasDefault) {
                                $code[] = [VmOp::GLOBAL_REF, $mangled . "\x01i"];
                            }
                        }
                    }
                }
                // 嵌套定义（function/class/interface/trait/fn）：定位其开大括号后整体跳过函数体
                if (in_array($tk, [T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_FN], true)) {
                    $j = $i + 1;
                    while ($j < $n) {
                        $tt = $body[$j];
                        if ($tt === '{') {
                            break;
                        }
                        if ($tt === ';' && $tk !== T_FN) {
                            break; // 无函数体的接口/抽象声明，不进入跳过模式
                        }
                        $j++;
                    }
                    if ($j < $n && $body[$j] === '{') {
                        $i = $j + 1;   // 跳过开括号本身
                        $skipDepth = 1; // 进入嵌套定义体
                        continue;
                    }
                }
                $stmtStart = false;
                $i++;
                continue;
            }
            // 非数组 token（标点/括号）
            if ($t === '{' || $t === '}' || $t === ';' || $t === ':') {
                $stmtStart = true;
            }
            $i++;
        }
    }

    /**
     * 编译 `static $x = expr;`（可多个，逗号分隔）静态局部变量声明。
     *
     * PHP 语义：static 局部变量跨函数调用保持值——首次执行到声明时求值一次并保存，
     * 后续调用保留旧值（不再求值）；无默认值者为 null。作用域为整个函数/方法体。
     *
     * 实现（复用 GLOBAL_REF 共享帧机制，无需新 opcode / Program 表 / 序列化格式）：
     *  - 每次调用都 GLOBAL_REF 把帧槽位绑到共享帧（跨调用持久）；
     *  - 带默认值时用一次性初始化守卫（flag 槽位）保证默认表达式只求值一次；
     *  - 变量读写/自增经 VmExprTrait::varName() 路由到该共享槽位。
     * 触发条件：compileStatementInner 仅在 $this->curScopeId 非空（函数/方法作用域）时分发至此。
     *
     * @param array<int,array<int,mixed>> $code
     */
    private function compileStaticLocal(Cursor $c, array &$code): void
    {
        $c->next(); // 消费 T_STATIC
        while (true) {
            $c->skipWs();
            if (!$c->is(T_VARIABLE)) {
                break;
            }
            $var = $c->expectText(T_VARIABLE); // 含 $ 前缀
            $mangled = $this->staticLocalName($this->curScopeId, $var);
            // 登记：本函数内该变量的读写/自增统一路由到共享槽位
            $this->curStatic[$var] = $mangled;
            // 每次调用重新绑定共享帧槽位（跨调用保持）
            $code[] = [VmOp::GLOBAL_REF, $mangled];
            $c->skipWs();
            if ($c->is('=')) {
                $c->next();
                $default = $c->collectUntilTop(';', ',');
                $flag = $mangled . "\x01i";
                $code[] = [VmOp::GLOBAL_REF, $flag];
                // flag 为真（已初始化）则跳过；否则求值默认表达式一次并置位 flag
                $code[] = [VmOp::PUSH_V, $flag];
                $jz = count($code);
                $code[] = [VmOp::JNZ, 0];
                $this->compileExpr($default, $code);
                $code[] = [VmOp::POP_V, $mangled];
                $code[] = [VmOp::PUSH_C, true];
                $code[] = [VmOp::POP_V, $flag];
                $code[$jz][1] = count($code) - ($jz + 1);
            }
            $c->skipWs();
            if ($c->is(',')) {
                $c->next();
                continue;
            }
            break;
        }
        $c->skipWs();
        if ($c->is(';')) {
            $c->next();
        }
    }

    /**
     * 编译 return 表达式：优先纯字节码；遇到局部 VmUnsupported（且不含 yield、
     * 非 fileFallback 等必须整文件回退的形态）时，仅让【表达式求值】经 EVAL_STMT
     * 在原生类/命名空间作用域执行并把结果写回临时帧槽，随后仍由 VM 自身发出 RET
     * 或 finally 延后返回。避免 eval 的 return 不从外层函数返回的问题，同时把
     * 原本整文件不透明回退（如 return $this->cache[$k] = $v）缩减为单次局部表达式回退。
     *
     * @param array<int,mixed> $expr
     * @param array<int,array<int,mixed>> $code
     */
    private function compileReturnExprOrLocalEval(array $expr, array &$code): void
    {
        $mark = count($code);
        try {
            $this->compileExpr($expr, $code);
            return;
        } catch (VmUnsupported $e) {
            array_splice($code, $mark);
            $sig = $this->trimWs($expr);
            if (!empty($sig) && end($sig) === ';') { array_pop($sig); }
            $hasYield = false;
            foreach ($sig as $tk) {
                if (is_array($tk) && ($tk[0] === T_YIELD || $tk[0] === T_YIELD_FROM)) { $hasYield = true; break; }
            }
            if ($e->fileFallback || $hasYield
                || ($this->referencesVmClass($sig) && !$this->preservedRealSymbols)
                || ($this->hasClassScopeRef($sig) && !$this->preservedRealSymbols && $this->curEvalScopeClass === null)) {
                throw $e;
            }
            if (getenv('OBF_VM_DEBUG')) {
                fwrite(STDERR, "[EVAL_FALLBACK:return-expr] " . $e->getMessage() . "\n");
            }
            $slot = '$__awaRv' . ($this->tempSeq++);
            $evalBody = $slot . ' = (' . $this->detokenize($this->rewriteClassRefsForEval($sig)) . ');';
            if ($this->curNs !== '' || $this->curEvalUses !== []) {
                $nsHead = $this->curNs !== '' ? 'namespace ' . $this->curNs : 'namespace';
                $evalBody = $nsHead . " {\n" . implode("\n", $this->curEvalUses) . "\n" . $evalBody . "\n}\n";
            }
            $code[] = [VmOp::PUSH_C, $this->curEvalScopeClass];
            $code[] = [VmOp::PUSH_C, $evalBody];
            $code[] = [VmOp::EVAL_STMT];
            $code[] = [VmOp::PUSH_V, $slot];
        }
    }

    /**
     * 引用返回函数（function &g()）的 return <expr> 桥接插桩：
     * 把返回目标绑到桥接槽 "\x01rr"——CALL_RR 调用返回后据此把目标
     * 引用绑到调用方帧槽（PHP: $r=&g() 后 $r=9 改的是 g 内的 $s）。
     * 目标限「简单变量 / 变量+下标属性链」，复用引用赋值链式桥接；
     * 其余形态（常量/运算/调用结果）抛 VmUnsupported，语句级回退保底。
     *
     * @param array<int,mixed> $expr
     * @param array<int,array<int,mixed>> $code
     */
    private function emitReturnRefBridge(array $expr, array &$code): void
    {
        $sig = $this->trimWs($expr);
        if ($sig === []) {
            throw new VmUnsupported('VM 引用返回的 return 无目标（已回退）');
        }
        $first = $sig[0];
        if (!(is_array($first) && $first[0] === T_VARIABLE)) {
            throw new VmUnsupported('VM 引用返回的目标必须是变量（已回退）');
        }
        if (count($sig) === 1) {
            // 简单变量：直接绑桥接槽（帧槽名过 varName 路由 static 局部等）
            $code[] = [VmOp::MAKE_REF, "\x01rr", $this->varName($first[1])];
            return;
        }
        // 变量 + 后缀链（$a[0] / $this->p ...）：复用链式桥接，末级 dst=桥接槽
        $this->compileRefAssignRHS(new Cursor($sig), "\x01rr", $code);
    }

    // ========================================================================
    // try / catch / finally（异常真编译）
    // ========================================================================
    /**
     * 编译 try/catch/finally。
     *
     * 布局（异常表条目见下方注释）：
     *   [try 体]                        保护区间 [tryStart, tryEnd)
     *   JMP normalJmp                  正常完成 → 跳过 catch 处理器、进 finally/收尾
     *   [catch1 体]  JMP catchEndJmp    仅经异常表路由进入；末尾跳到 finally（或收尾）
     *   [catch2 体]  JMP catchEndJmp
     *   ...
     *   [finally 体]  EX_FINALLY_ENTER / 体 / EX_FINALLY_END   有 finally 时存在
     *   [收尾点]
     *
     * 异常表条目：[tryStart, end, handlerPc, kind, type, varName]
     *   catch  : end = tryEnd（仅 try 体被 catch 捕获）；type 为异常类型（'' 表任意 Throwable）
     *   finally: end = catchesEnd（覆盖 try 体 + 全部 catch，保证 catch 内抛出也先跑 finally）；
     *            handlerPc = finally 块起始（pending 待重抛异常置位后入 finally）。
     *
     * finally 内 return / catch 内未捕获异常 / try 体未捕获异常 的语义：均先执行 finally，
     * 由 EX_FINALLY_END 统一收尾（按 $__pending / $__ctl 决定重抛或返回）。
     *
     * @param array<int,array<int,mixed>> $code
     */
    private function compileTry(Cursor $c, array &$code): void
    {
        $c->expect(T_TRY);
        $c->expect('{');
        $tryBody = $c->untilMatchBrace();

        // 先解析（消费）catch 与 finally 结构，确定是否存在 finally —— 保护区内的 return
        // 需据此决定是否延后（finally 必须先行）。解析阶段只收 token，不编译。
        $catches = [];
        while (true) {
            $c->skipWs();
            $t = $c->peek();
            if (!is_array($t) || $t[0] !== T_CATCH) {
                break;
            }
            $c->next();
            $c->expect('(');
            $types = $this->parseCatchTypes($c);
            $varName = '';
            $c->skipWs();
            $vt = $c->peek();
            if (is_array($vt) && $vt[0] === T_VARIABLE) {
                $varName = '$' . ltrim($vt[1], '$');
                $c->next();
            }
            $c->expect(')');
            $c->expect('{');
            $cb = $c->untilMatchBrace();
            $catches[] = ['types' => $types, 'varName' => $varName, 'body' => $cb];
        }
        $c->skipWs();
        $ft = $c->peek();
        $hasFinally = is_array($ft) && $ft[0] === T_FINALLY;
        $finallyBody = null;
        if ($hasFinally) {
            $c->next();
            $c->expect('{');
            $finallyBody = $c->untilMatchBrace();
        }

        // 推入异常控制栈：保护区内的 return 据此延后到 finally（仅当 hasFinally）
        $this->tryStack[] = ['finallyPc' => null, 'retJmps' => [], 'hasFinally' => $hasFinally];

        $tryStart = count($code);
        $this->compileBlock($tryBody, $code);
        $tryEnd = count($code);

        // 正常完成落点（跳过 catch 处理器）
        $normalJmp = count($code);
        $code[] = [VmOp::JMP, 0];

        // catch 处理器（仅经异常表路由进入；正常路径不会落入）
        $catchJmps = [];
        foreach ($catches as $catch) {
            $catchPc = count($code);
            $this->compileBlock($catch['body'], $code);
            if ($catch['types'] === []) {
                $this->curSegET[] = [$tryStart, $tryEnd, $catchPc, 'catch', '', $catch['varName']];
            } else {
                foreach ($catch['types'] as $ty) {
                    $this->curSegET[] = [$tryStart, $tryEnd, $catchPc, 'catch', $ty, $catch['varName']];
                }
            }
            $catchJmps[] = count($code);
            $code[] = [VmOp::JMP, 0];
        }
        $catchesEnd = count($code);

        $top = count($this->tryStack) - 1;
        if ($hasFinally) {
            $finallyPc = count($code);
            // finally 表项区间 [tryStart, finallyPc)：覆盖 try 体 + 全部 catch（保证 catch
            // 内抛出也先跑 finally），但【排除 finally 自身执行体】——否则 finally 末尾
            // EX_FINALLY_END 重抛 pending 时会被【同一】 finally 表项再次捕获，造成死循环 /
            // finally 被吞。重抛点（pc=finallyPc 起）已落在表项区间外，自然由【外层】 handler 接管。
            $this->curSegET[] = [$tryStart, $finallyPc, $finallyPc, 'finally', ''];
            // 回填：正常落 JMP / 各 catch 末尾 JMP / 延后返回 JMP → finally 起始
            $this->patch($code, $normalJmp);
            foreach ($catchJmps as $jj) {
                $this->patch($code, $jj);
            }
            foreach ($this->tryStack[$top]['retJmps'] as $rj) {
                $this->patch($code, $rj);
            }
            $this->tryStack[$top]['finallyPc'] = $finallyPc;
            $this->inFinally = true;
            $code[] = [VmOp::EX_FINALLY_ENTER];
            $this->compileBlock($finallyBody, $code);
            $code[] = [VmOp::EX_FINALLY_END];
            $this->inFinally = false;
        } else {
            // 无 finally：正常落点 / catch 末尾 → 收尾（catch 之后），等价于顺序落下
            $this->patch($code, $normalJmp);
            foreach ($catchJmps as $jj) {
                $this->patch($code, $jj);
            }
        }
        array_pop($this->tryStack);
    }

    /**
     * 解析 catch 的类型列表（支持单类型与联合类型 A|B 及命名空间前缀 \Ns\T）。
     * 调用方已消费 '('；本方法消费类型 token，停在 ')' 或变量前。
     * @return array<int,string>
     */
    private function parseCatchTypes(Cursor $c): array
    {
        $types = [];
        $nameToks = [T_STRING, T_NS_SEPARATOR, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED];
        while (true) {
            $c->skipWs();
            $t = $c->peek();
            if (!is_array($t) || !in_array($t[0], $nameToks, true)) {
                break;
            }
            $name = '';
            while (true) {
                $c->skipWs();
                $nt = $c->peek();
                if (is_array($nt) && in_array($nt[0], $nameToks, true)) {
                    $name .= $nt[1];
                    $c->next();
                } else {
                    break;
                }
            }
            $types[] = $name;
            $c->skipWs();
            $nt = $c->peek();
            if (is_string($nt) && $nt === '|') {
                $c->next();
                continue;
            }
            break;
        }
        return $types;
    }

    /**
     * 延后返回：当前 try/finally 保护区内的 return 不能直接 RET，须先跳到 finally 收尾。
     * 保存返回控制（ctl=1 带值 / ctl=2 void）后，把 JMP 占位记入最内层 tryStack 项，
     * 待 finally 起始 pc 确定后由 compileTry 统一回填。
     * @param array<int,array<int,mixed>> $code
     */
    private function emitJumpToFinally(array &$code): void
    {
        $top = count($this->tryStack) - 1;
        $jmp = count($code);
        $code[] = [VmOp::JMP, 0];
        if ($top >= 0) {
            $this->tryStack[$top]['retJmps'][] = $jmp;
        }
    }

    /**
     * 发射一条 include/require 逻辑：
     *  - 计划项带 embed id（构建期已静态解析并嵌入）→ INCLUDE_EMBED；
     *  - 计划项标记循环包含 → 压 true（视为已包含过）；
     *  - 其余（动态路径 / 目标不存在）→ 编译路径表达式 + INCLUDE_RT 运行期真实包含。
     * @param array<int,array<int,mixed>> $code
     */
    private function emitInclude(int $kw, Cursor $c, array &$code): void
    {
        $once = in_array($kw, [T_INCLUDE_ONCE, T_REQUIRE_ONCE], true);
        $require = in_array($kw, [T_REQUIRE, T_REQUIRE_ONCE], true);
        // @include 的诊断抑制（parseUnary 置位，这里取用即清）
        $suppress = $this->suppressInc;
        $this->suppressInc = false;
        $entry = $this->nextIncludeEntry();
        if ($entry !== null && $entry['cycle']) {
            // 构建期发现的循环包含：PHP include_once 的务实行为——直接跳过
            $this->collectIncludePath($c);   // 消费路径 token，避免残余 token 触发回退
            $code[] = [VmOp::PUSH_C, true];
            return;
        }
        if ($entry !== null && $entry['embed'] !== null) {
            $this->collectIncludePath($c);   // 消费路径 token，避免残余 token 触发回退
            $code[] = [VmOp::INCLUDE_EMBED, (int) $entry['embed'], $once ? 1 : 0];
            return;
        }
        // 运行期 include：路径表达式按普通表达式编译（值留栈），再发 INCLUDE_RT。
        // 目标文件在构建期不存在时也走此路——运行期由 PHP 原生产生
        // warning（include）/ fatal error（require），与原生语义一致。
        $expr = $this->collectIncludePath($c);
        $this->compileExpr($expr, $code);
        $flags = ($once ? 1 : 0) | ($require ? 2 : 0) | ($suppress ? 4 : 0);
        $code[] = [VmOp::INCLUDE_RT, $flags];
    }

    /**
     * 收集 include/require 的路径表达式 token。
     * PHP 原生中 include/require 的操作数是完整表达式（优先级高于三元与逻辑关键字，
     * 如 `include $a . '/b.php'`、`require (__DIR__ . '/c.php')`、`include $p ?: $def`）。
     * 因此收集到深度 0 的语句结束符（; , 或外层 ) ] ）为止，交由 compileExpr 完整
     * 编译并自行校验残余 token；仅额外避开更低优先级的 and/or/xor 关键字与块结束标记。
     *
     * @return array<int,mixed>
     */
    private function collectIncludePath(Cursor $c): array
    {
        $out = [];
        $depth = 0;
        while (!$c->eof()) {
            $t = $c->peek();
            if (is_string($t)) {
                if ($t === '(' || $t === '[' || $t === '{') {
                    $depth++;
                    $out[] = $c->next();
                    continue;
                }
                if ($t === ')' || $t === ']' || $t === '}') {
                    if ($depth === 0) {
                        break;   // 收尾上一层上下文
                    }
                    $depth--;
                    $out[] = $c->next();
                    continue;
                }
                if ($depth === 0 && ($t === ';' || $t === ',')) {
                    break;
                }
                $out[] = $c->next();
                continue;
            }
            $id = $t[0];
            if ($id === T_CLOSE_TAG || $id === T_OPEN_TAG) {
                break;
            }
            if ($depth === 0 && in_array($id, [
                T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR,
                T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ELSE, T_ELSEIF,
            ], true)) {
                break;
            }
            if (in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            }
            $out[] = $c->next();
        }
        return $out;
    }

    private function compileEcho(Cursor $c, array &$code): void
    {
        $c->skipWs();
        while (!$c->is(';') && !$c->eof()) {
            $expr = $c->collectUntilTop(',', ';');
            $this->compileExpr($expr, $code);
            $code[] = [VmOp::ECHO];
            $c->skipWs();
            if ($c->is(',')) {
                $c->next();
                $c->skipWs();
            }
        }
    }

    /**
     * @param array<int,array<int,mixed>> $code
     */

}
