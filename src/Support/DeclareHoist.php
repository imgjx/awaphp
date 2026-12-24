<?php
/**
 * 文件头语句提升（DeclareHoist）
 *
 * 背景：PHP 对"文件头部"有两条硬性约束——
 *   1. `declare(strict_types=1);` 必须是【脚本的第一条语句】（注释与空白不算语句）；
 *   2. `namespace X;` / `namespace X {` 必须是第一条语句，或紧跟在 declare 之后。
 *
 * 反调试 / 防 hook / 防篡改等壳的形态是"在载荷前面插入一段守卫代码"，于是原本位于
 * 文件首行的 declare / namespace 就被挤到了守卫之后 → 产物直接致命错误：
 *   "strict_types declaration must be the very first statement"
 *   "Namespace declaration statement has to be the very first statement or after any declare call"
 * 这些壳又不能把载荷塞进 eval（守卫与载荷就不在同一作用域了），所以正确做法是：
 * 把文件头部这些"必须在最前"的语句留在开标签之后、守卫之前——即"提升"到真正的最前面。
 *
 * 本类只做一件事：把源码切成 [前缀(开标签 + 前导 declare / namespace), 余下正文]。
 * 守卫插在前缀之后，既满足 PHP 的头部约束，又仍在任何业务语句执行之前运行。
 */

declare(strict_types=1);

final class DeclareHoist
{
    /**
     * v1.2.7：用 token_get_all 定位【真正的】首个 PHP 开标签，返回 [字节偏移, 长度]。
     *
     * 正则 `/<\?(php)?/i` 会把内联 HTML 里的短回显标签（如 HTML 注释内的 echo 标签）的 `<?` 当成开标签，
     * 令守卫注入到 HTML 输出中间，破坏运行期逐字节一致。token 化后：
     *   - 优先返回第一个 T_OPEN_TAG（`<?php` / 短开标签 `<?`，取决于 short_open_tag）；
     *   - 若整份文件只有 `<?=`（T_OPEN_TAG_WITH_ECHO）而无 T_OPEN_TAG，则退回第一个 `<?=`，
     *     因为守卫必须落在某段可执行 PHP 之前才不会变成页面文本。
     * 找不到任何开标签时返回 null。
     *
     * @return array{int,int}|null
     */
    private static function firstOpenTagOffset(string $code): ?array
    {
        if ($code === '') {
            return null;
        }
        try {
            $tokens = token_get_all($code);
        } catch (Throwable) {
            // token 化失败时退回保守正则：只认 `<?php`，绝不匹配 `<?=`。
            if (preg_match('/<\?php/i', $code, $m, PREG_OFFSET_CAPTURE)) {
                return [(int) $m[0][1], strlen((string) $m[0][0])];
            }
            return null;
        }
        $echoFallback = null;
        $off = 0;
        foreach ($tokens as $t) {
            $text = is_array($t) ? (string) $t[1] : (string) $t;
            $id = is_array($t) ? $t[0] : null;
            if ($id === T_OPEN_TAG) {
                return [$off, strlen($text)];
            }
            if ($id === T_OPEN_TAG_WITH_ECHO && $echoFallback === null) {
                $echoFallback = [$off, strlen($text)];
            }
            $off += strlen($text);
        }
        return $echoFallback;
    }

    /**
     * 切分源码：前缀含 PHP 开标签与前导的 declare / namespace 语句头，正文为其余部分。
     * 无开标签时前缀为空。括号式命名空间 `namespace X {` 只把"到 `{` 为止"的部分并入
     * 前缀（守卫因此落在该命名空间块内部的第一条语句位置，语义仍正确）。
     *
     * @return array{prefix:string, body:string}
     */
    public static function split(string $code): array
    {
        // v1.2.7：不能用正则 `/<\?(php)?/i` 找首个开标签——它会匹配【内联 HTML 注释里的
        // 短回显标签】的 `<?`，导致守卫被插到 HTML 输出中间，运行期
        // 逐字节不一致。改用 token_get_all 定位真正的 T_OPEN_TAG（必要时退到 T_OPEN_TAG_WITH_ECHO）。
        $open = self::firstOpenTagOffset($code);
        if ($open === null) {
            return ['prefix' => '', 'body' => $code];
        }
        $prefix  = substr($code, 0, $open[0] + $open[1]);
        $body    = substr($code, $open[0] + $open[1]);

        $ws = '(?:[ \t\r\n]|\/\*.*?\*\/|\/\/[^\n]*(?:\n|\z)|#[^\n]*(?:\n|\z))*';
        // declare(...) ; —— 值必须是字面量，故用 [^;{}]* 限制在同一条语句内；
        // 中间与末尾都用 $ws（含注释）而非 \s*，兼容 `declare /* x */ (strict_types=1)` /
        // `declare(...) /* x */ ;` 这两种被壳层插注释切开的形态。
        $declare = 'declare' . $ws . '\([^;{}]*\)' . $ws . ';';
        // namespace X; / namespace X {（`namespace\foo()` 运算符形式没有空白，不会误配）
        // 允许 namespace 与名字之间、名字与终止符（;/{）之间夹注释：
        //   `namespace /* x */ app;` / `namespace app /* x */ ;` / `namespace app /* x */ {`
        // 无名全局块 namespace { 也必须纳入前缀：否则守卫会被插到第一个括号式命名空间块之外，
        // 触发 "Namespace declaration statement has to be the very first statement" / "No code may exist outside..."。
        $ns = 'namespace' . $ws . '(?:[A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]*' . $ws . ')?[;{]';

        while (true) {
            if (!preg_match('/\A(' . $ws . ')(' . $declare . '|' . $ns . ')/is', $body, $mm)) {
                break;
            }
            $prefix .= "\n" . $mm[2];
            $body = substr($body, strlen($mm[0]));
        }

        return ['prefix' => $prefix, 'body' => $body];
    }

    /**
     * 序言归一（字符串版，用于壳层包裹之后）：把被壳层推离首位的
     * `declare(strict_types=1)` / `namespace X;` / `namespace X {` 语句重新提到
     * `<?php` 之后最前，避免产物 "strict_types declaration must be the very first statement"
     * 或 "Namespace declaration statement has to be the very first statement"。
     *
     * 与 split() 的区别：split() 只能提取"开标签之后连续的前缀"；本方法扫描整段代码，
     * 把散落在正文中间的序言语句也搬回最前——壳层注入的守卫代码把 declare 挤到中部时，
     * split() 无能为力，必须靠本方法兜底。
     *
     * 幂等：declare/namespace 本就在最前的文件原样返回。无开标签的片段流原样返回。
     *
     * @return string
     */
    public static function reconcile(string $code): string
    {
        // 全程基于 token_get_all 解析，不再用正则扫原始字符串：
        // 旧正则 preg_replace_callback 会把【注释/文档字符串里的字面文本 "declare()"】
        // （例如 LogicRewriter.php 注释中的 `declare() 内完全跳过`）当成真 declare 语句
        // 抽到文件头，生成裸 `declare();` 导致 Parse error（anti_debug / anti_hook 壳回滚根因）。
        try {
            $raw = token_get_all($code);
        } catch (Throwable) {
            return $code;
        }
        $list = [];
        $openIdx = -1;
        foreach ($raw as $t) {
            $id = is_array($t) ? (int) $t[0] : -1;
            $txt = is_array($t) ? (string) $t[1] : (string) $t;
            if ($openIdx < 0 && ($id === T_OPEN_TAG || $id === T_OPEN_TAG_WITH_ECHO)) {
                $openIdx = count($list);
            }
            $list[] = [$id, $txt];
        }
        if ($openIdx < 0) {
            return $code;
        }
        $n = count($list);
        // 1) 收集开标签后的前导序言（空白/注释 + 简单 declare(...); + namespace ...;/{）
        $leadEnd = $openIdx + 1;
        $lastKind = '';
        while (true) {
            $p = self::reconcileSkipTrivia($list, $leadEnd, $n);
            $end = self::reconcileMatchStmt($list, $p, $n, $kind);
            if ($end === null) {
                break;
            }
            $leadEnd = $end;
            $lastKind = $kind;
        }

        // 2) 扫描正文（仅花括号深度 0 处，避免把函数内局部 declare(ticks=1) 搬走），
        //    提取真实的 T_DECLARE / T_NAMESPACE 序言到文件头
        $moved = '';
        $removed = [];
        $depth = 0;
        $i = $leadEnd;
        while ($i < $n) {
            [$id, $txt] = $list[$i];
            if ($id === -1) {
                if ($txt === '{') { $depth++; }
                elseif ($txt === '}') { $depth = max(0, $depth - 1); }
            }
            if ($depth === 0 && ($id === T_DECLARE || $id === T_NAMESPACE)) {
                $end = self::reconcileMatchStmt($list, $i, $n, $kind);
                if ($end !== null) {
                    // 括号式 namespace X { 头只在最前序言中原位保留，绝不从正文中途搬运
                    //（多段括号命名空间若被搬到前面会嵌套进前一段块，造成致命语法错误）。
                    if ($kind === 'ns' && $list[$end - 1][1] === '{') {
                        $i = $end;
                        $depth++;
                        continue;
                    }
                    $moved .= "\n" . self::reconcileJoinRange($list, $i, $end);
                    for ($k = $i; $k < $end; $k++) {
                        $removed[$k] = true;
                    }
                    $lastKind = $kind;
                    $i = $end;
                    continue;
                }
            }
            $i++;
        }
        if ($moved === '') {
            return $code; // 无散落序言，原样返回（幂等）
        }

        $out = '';
        for ($k = 0; $k < $n; $k++) {
            if (isset($removed[$k])) {
                continue;
            }
            if ($k === $leadEnd) {
                $out .= $moved;
            }
            $out .= $list[$k][1];
        }
        if ($leadEnd >= $n) {
            $out .= $moved;
        }
        return $out;
    }

    /** 跳过空白与注释 token，返回下一个非 trivia 下标 */
    private static function reconcileSkipTrivia(array $list, int $i, int $n): int
    {
        while ($i < $n) {
            $id = $list[$i][0];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                $i++;
                continue;
            }
            break;
        }
        return $i;
    }

    private static function reconcileJoinRange(array $list, int $a, int $b): string
    {
        $s = '';
        for ($i = $a; $i < $b; $i++) {
            $s .= $list[$i][1];
        }
        return $s;
    }

    /**
     * 若下标 $i 处是一条简单 `declare(...);` 或 `namespace Name;` / `namespace Name {`，
     * 返回语句结束（含 `;` 或 `{`）后的 token 下标；否则返回 null。不跨注释/字符串误配。
     */
    private static function reconcileMatchStmt(array $list, int $i, int $n, ?string &$kind): ?int
    {
        if ($i >= $n) { return null; }
        $id = $list[$i][0];
        if ($id === T_DECLARE) {
            $p = self::reconcileSkipTrivia($list, $i + 1, $n);
            if ($p >= $n || $list[$p][1] !== '(') { return null; }
            $depth = 1;
            $p++;
            while ($p < $n && $depth > 0) {
                $t = $list[$p][1];
                if ($list[$p][0] === -1) {
                    if ($t === '(') { $depth++; }
                    elseif ($t === ')') { $depth--; }
                    elseif ($t === ';' || $t === '{' || $t === '}') { return null; }
                }
                $p++;
            }
            if ($depth !== 0) { return null; }
            $p = self::reconcileSkipTrivia($list, $p, $n);
            if ($p < $n && $list[$p][0] === -1 && $list[$p][1] === ';') {
                $kind = 'declare';
                return $p + 1;
            }
            return null;
        }
        if ($id === T_NAMESPACE) {
            $p = self::reconcileSkipTrivia($list, $i + 1, $n);
            $sawName = false;
            while ($p < $n) {
                $pid = $list[$p][0];
                if ($pid === T_STRING || $pid === T_NS_SEPARATOR || (defined('T_NAME_QUALIFIED') && $pid === T_NAME_QUALIFIED)) {
                    $sawName = true;
                    $p = self::reconcileSkipTrivia($list, $p + 1, $n);
                    continue;
                }
                break;
            }
            // 括号全局命名空间 namespace { 允许无名字；其余 namespace 必须带名字
            if (!$sawName && ($p >= $n || $list[$p][0] !== -1 || $list[$p][1] !== '{')) {
                return null;
            }
            if ($p < $n && $list[$p][0] === -1 && ($list[$p][1] === ';' || $list[$p][1] === '{')) {
                $kind = 'ns';
                return $p + 1;
            }
            return null;
        }
        return null;
    }

    /**
     * token 流版本：返回"文件头可插入语句"的位置下标——即第一个 T_OPEN_TAG 之后、
     * 越过前导 declare(...) ; 与 namespace X; / namespace X { 之后的那个 token 下标。
     *
     * 供 token 层注入器（字符串密钥安装、废代码、统计钩子等）使用：
     * 在返回的下标处 splice 一条语句，既不会把 declare/namespace 挤成"非首语句"，
     * 括号式 namespace 时注入点又落在块内（语义仍正确）。
     * 找不到开标签时返回 -1（调用方自行兜底追加）。
     */
    public static function headInsertIndex(array $tokens): int
    {
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || $tok[0] !== T_OPEN_TAG) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n) {
                $t2 = $tokens[$j];
                if (is_array($t2)
                    && in_array($t2[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                    $j++;
                    continue;
                }
                if (is_array($t2) && $t2[0] === T_DECLARE) {
                    // 跳过 declare(...) ;（括号配对后遇 ';'' 结束）
                    $depth = 0;
                    while ($j < $n) {
                        $t3 = $tokens[$j];
                        if ($t3 === '(') {
                            $depth++;
                        } elseif ($t3 === ')') {
                            $depth--;
                        } elseif ($t3 === ';' && $depth === 0) {
                            $j++;
                            break;
                        }
                        $j++;
                    }
                    continue;
                }
                if (is_array($t2) && $t2[0] === T_NAMESPACE) {
                    // 跳过 namespace X; / namespace X {（插入点在 ';'/'{' 之后）
                    while ($j < $n) {
                        $t3 = $tokens[$j];
                        if ($t3 === ';' || $t3 === '{') {
                            $j++;
                            break;
                        }
                        $j++;
                    }
                    continue;
                }
                break;
            }
            return $j;
        }
        return -1;
    }

    /**
     * 序言归一（安全网）：强制 declare / namespace 序言位于文件头部。
     *
     * token 层注入器（动态垃圾、统计钩子、字符串密钥安装等）若把语句插进
     * declare 与 namespace 之间（或 declare 之前），产物直接致命：
     *   "Namespace declaration statement has to be the very first statement
     *    or after any declare call in the script"
     * 这类错位无法用 headInsertIndex 单点预防（先犯错的注入器会把后续注入器
     * 一起堵在错位点），故在 token 流出口做一次归一：把序言区里的"错位语句"
     * 整体搬到序言（declare / namespace）之后，头部约束恒成立。
     *
     * 幂等；无开标签的片段流原样返回。括号式 namespace X { 时错位语句搬进块内。
     *
     * @param array<int,mixed> $tokens
     * @return array<int,mixed>
     */
    public static function normalizeTokens(array $tokens): array
    {
        $n = count($tokens);
        $ot = -1;
        for ($i = 0; $i < $n; $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_OPEN_TAG) {
                $ot = $i;
                break;
            }
        }
        if ($ot < 0) {
            return $tokens;
        }

        $isWs = static fn ($t): bool => is_array($t)
            && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true);

        // namespace 语句 vs namespace\X 运算符（PHP 7.4 形态；PHP8 里后者是 T_NAME_RELATIVE）
        $isNsStmt = static function (int $i) use ($tokens, $n): bool {
            $t = $tokens[$i];
            if (!is_array($t)) {
                return false;
            }
            if ($t[0] === T_DECLARE) {
                return true;
            }
            if ($t[0] !== T_NAMESPACE) {
                return false;
            }
            if ($i + 1 < $n && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_NS_SEPARATOR) {
                return false;
            }
            return true;
        };

        // 消费一条 declare(...) ; 或 namespace X ;/namespace X { 语句，返回语句后的下标
        $consumeStmt = static function (int $i, bool $braceOk) use ($tokens, $n): int {
            $depth = 0;
            for (; $i < $n; $i++) {
                $t = $tokens[$i];
                if ($t === '(' || $t === '[') {
                    $depth++;
                } elseif ($t === ')' || $t === ']') {
                    $depth--;
                } elseif ($t === '{' && $braceOk && $depth === 0) {
                    return $i + 1;
                } elseif ($t === ';' && $depth === 0) {
                    return $i + 1;
                }
            }
            return $n;
        };

        // 反复搬运，直到序言区干净（每轮至少解决一个错位段，轮数受序言关键字数上界约束）
        for ($pass = 0; $pass < 32; $pass++) {
            $i = $ot + 1;
            $prologueEnd = null;   // namespace 语句结束点（一旦出现即终止序言）
            $d = null;             // 首个错位 token 下标
            while ($i < $n) {
                if ($isWs($tokens[$i])) {
                    $i++;
                    continue;
                }
                if ($isNsStmt($i)) {
                    $isNs = is_array($tokens[$i]) && $tokens[$i][0] === T_NAMESPACE;
                    $i = $consumeStmt($i, $isNs);
                    if ($isNs) {
                        $prologueEnd = $i;
                        break;
                    }
                    continue;
                }
                $d = $i;
                break;
            }
            if ($d === null || $prologueEnd !== null && $d >= $prologueEnd) {
                return $tokens; // 序言区无错位（或 namespace 之后的正文）——完成
            }
            // 找错位段之后的下一个序言关键字；找不到则无需搬动
            $k = null;
            for ($j = $d + 1; $j < $n; $j++) {
                if ($isNsStmt($j)) {
                    $k = $j;
                    break;
                }
            }
            if ($k === null) {
                return $tokens;
            }
            // 搬运区间 [d, k) → 下一条序言语句结束点之后
            $span = array_slice($tokens, $d, $k - $d);
            $isNs = is_array($tokens[$k]) && $tokens[$k][0] === T_NAMESPACE;
            $end = $consumeStmt($k, $isNs); // 原始下标：语句结束点
            array_splice($tokens, $d, $k - $d);
            $insertAt = $end - ($k - $d);
            if ($insertAt < 0) {
                $insertAt = 0;
            }
            array_splice($tokens, $insertAt, 0, $span);
            $n = count($tokens);
        }
        return $tokens;
    }
}
