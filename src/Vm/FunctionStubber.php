<?php
/**
 * 顶层具名函数原生桩（FunctionStubber）
 *
 * 纯 VM 与类保留 VM（CPV）都会把源码里的顶层具名函数编译进 VM 字节码 `funcs` 段，
 * 而不在 PHP 原生函数表中产生同名函数。于是跨文件调用、`use function` 导入、
 * 字符串回调（call_user_func('Ns\\fn')）、`function_exists` 与局部 EVAL_STMT 回退
 * 都找不到这些函数。
 *
 * 本类在不改变字节码的前提下，为产物中的无条件顶层具名函数发射真实 PHP 函数桩：
 *  - 每个桩保留原参数类型/默认值/引用/可变参数与返回类型，调用全局委托函数回到
 *    所属产物的 VM `funcs` 段执行，并按形参规格把 by-ref 形参结果写回调用方；
 *  - 每个桩用 `if (!\function_exists('FQCN'))` 包裹，避免同函数跨文件重复声明致命；
 *  - 命名空间分组使用括号式 `namespace X { ... }`，尾部运行时统一放入 `namespace { ... }`
 *    （全为全局命名空间时保持平铺，避免无谓的括号命名空间约束）。
 */

declare(strict_types=1);

final class FunctionStubber
{
    /**
     * 从源码提取无条件、命名空间顶层的具名函数（跳过类方法与块内条件声明）。
     *
     * @return array<int,array{ns:string,name:string,key:string,sig:string,bindRefs:array<int,string>,ret:string}>
     */
    public static function collect(string $src): array
    {
        $srcPlain = preg_replace('/^\s*<\?php/i', '', $src, 1);
        $srcPlain = preg_replace('/\?>\s*$/', '', (string) $srcPlain);
        if (trim((string) $srcPlain) === '') {
            return [];
        }
        $code = '<?php ' . $srcPlain;
        $raw = @token_get_all($code);
        if (!is_array($raw)) {
            return [];
        }
        // 规整为 [type|null, text, offset]
        $t = [];
        $off = 0;
        foreach ($raw as $tk) {
            if (is_array($tk)) {
                $text = (string) $tk[1];
                $t[] = [$tk[0], $text, $off];
                $off += strlen($text);
            } else {
                $t[] = [null, (string) $tk, $off];
                $off++;
            }
        }
        $n = count($t);
        $isSkip = static fn ($ty): bool => $ty === T_WHITESPACE || $ty === T_COMMENT || $ty === T_DOC_COMMENT;
        $nextSig = static function (int $from) use (&$t, $n, $isSkip): int {
            for ($k = $from; $k < $n; $k++) {
                if (!$isSkip($t[$k][0])) {
                    return $k;
                }
            }
            return $n;
        };

        $out = [];
        $curNs = '';
        $depth = 0;
        $topDepth = 0;
        $nsStack = [];

        for ($i = 0; $i < $n; $i++) {
            $type = $t[$i][0];
            $txt = $t[$i][1];
            if ($type === T_NAMESPACE) {
                // 排除相对名 namespace\Foo（T_NAME_RELATIVE 已合并，或 T_NAMESPACE 后跟 '\'）
                $j = $nextSig($i + 1);
                if ($j < $n && ($t[$j][1] === '\\')) {
                    continue;
                }
                $ns = '';
                $k = $i + 1;
                for (; $k < $n; $k++) {
                    $ty = $t[$k][0];
                    $tx = $t[$k][1];
                    if ($isSkip($ty)) {
                        continue;
                    }
                    if ($ty === T_STRING || $ty === T_NS_SEPARATOR
                        || (defined('T_NAME_QUALIFIED') && $ty === T_NAME_QUALIFIED)
                        || (defined('T_NAME_FULLY_QUALIFIED') && $ty === T_NAME_FULLY_QUALIFIED)) {
                        $ns .= $tx;
                        continue;
                    }
                    break;
                }
                $ns = trim($ns, '\\');
                if ($t[$k][1] === ';') {
                    $curNs = $ns;
                    $topDepth = 0;
                    $i = $k;
                    continue;
                }
                if ($t[$k][1] === '{') {
                    $nsStack[] = [$depth, $curNs, $topDepth];
                    $depth++;
                    $topDepth = $depth;
                    $curNs = $ns;
                    $i = $k;
                    continue;
                }
            }
            if ($type === null && $txt === '{') {
                $depth++;
                continue;
            }
            if ($type === null && $txt === '}') {
                $depth = max(0, $depth - 1);
                if (!empty($nsStack) && $nsStack[count($nsStack) - 1][0] === $depth) {
                    $st = array_pop($nsStack);
                    $curNs = $st[1];
                    $topDepth = $st[2];
                }
                continue;
            }
            if ($type !== T_FUNCTION || $depth !== $topDepth) {
                continue;
            }
            $j = $nextSig($i + 1);
            $isRefRet = false;
            if ($j < $n && $t[$j][1] === '&') {
                $isRefRet = true;
                $j = $nextSig($j + 1);
            }
            if ($j >= $n || $t[$j][0] !== T_STRING) {
                continue; // 匿名闭包
            }
            $fname = $t[$j][1];
            $p = $nextSig($j + 1);
            if ($p >= $n || $t[$p][1] !== '(') {
                continue;
            }
            // 找形参右括号
            $pd = 0;
            $closeParen = -1;
            for ($k = $p; $k < $n; $k++) {
                $tx = $t[$k][1];
                if ($tx === '(') {
                    $pd++;
                } elseif ($tx === ')') {
                    $pd--;
                    if ($pd === 0) {
                        $closeParen = $k;
                        break;
                    }
                }
            }
            if ($closeParen < 0) {
                continue;
            }
            // 函数体开 '{'（跳过返回类型）
            $bodyOpen = -1;
            for ($k = $closeParen + 1; $k < $n; $k++) {
                if ($t[$k][0] === null && $t[$k][1] === '{') {
                    $bodyOpen = $k;
                    break;
                }
            }
            if ($bodyOpen < 0) {
                continue;
            }
            // 函数体配平收尾 '}'（含字符串插值花括号）
            $bd = 1;
            $bodyClose = -1;
            for ($k = $bodyOpen + 1; $k < $n; $k++) {
                $ty = $t[$k][0];
                $tx = $t[$k][1];
                $isOpen = ($ty === null && $tx === '{')
                    || $ty === T_CURLY_OPEN
                    || (defined('T_DOLLAR_OPEN_CURLY_BRACES') && $ty === T_DOLLAR_OPEN_CURLY_BRACES);
                if ($isOpen) {
                    $bd++;
                } elseif ($ty === null && $tx === '}') {
                    $bd--;
                    if ($bd === 0) {
                        $bodyClose = $k;
                        break;
                    }
                }
            }
            if ($bodyClose < 0) {
                continue;
            }

            $sig = substr($code, $t[$i][2], $t[$bodyOpen][2] - $t[$i][2]);
            $sig = trim($sig);
            // 形参引用位与形参变量名（只绑定非可变参数的引用位）
            $bindRefs = [];
            $pd2 = 0;
            $inDefault = false;
            $pendingRef = false;
            $seenVariadic = false;
            $pIdx = 0;
            for ($k = $p + 1; $k < $closeParen; $k++) {
                $ty = $t[$k][0];
                $tx = $t[$k][1];
                if ($isSkip($ty)) {
                    continue;
                }
                if ($ty === null || $ty === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG || $ty === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
                    if ($tx === '(' || $tx === '[' || $tx === '{') {
                        $pd2++;
                    } elseif ($tx === ')' || $tx === ']' || $tx === '}') {
                        $pd2 = max(0, $pd2 - 1);
                    } elseif ($pd2 === 0 && !$inDefault && $tx === '&'
                        && (!defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') || $ty !== T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                        $pendingRef = true;
                    } elseif ($pd2 === 0 && $tx === ',') {
                        $inDefault = false;
                        $pendingRef = false;
                        $pIdx++;
                    } elseif ($pd2 === 0 && !$inDefault && $tx === '=') {
                        $inDefault = true;
                    }
                    continue;
                }
                if ($pd2 === 0 && !$inDefault && $ty === T_ELLIPSIS) {
                    $seenVariadic = true;
                    continue;
                }
                if ($pd2 === 0 && !$inDefault && $ty === T_VARIABLE) {
                    if ($pendingRef && !$seenVariadic) {
                        $bindRefs[$pIdx] = $tx;
                    }
                    $pendingRef = false;
                }
            }
            $sigClean = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', ' ', $sig);
            $isNoRet = (bool) preg_match('/:\s*(?:void|never)\b/i', $sigClean);
            $key = $curNs !== '' ? $curNs . '\\' . $fname : $fname;
            $out[] = [
                'ns'       => $curNs,
                'name'     => $fname,
                'key'      => $key,
                'sig'      => $sig,
                'bindRefs' => $bindRefs,
                'variadic' => $seenVariadic,
                'refRet'   => $isRefRet,
                'ret'      => $isNoRet ? '' : 'return ',
            ];
            // 跳过整个函数体，避免函数内的嵌套函数/花括号影响顶层深度
            $i = $bodyClose;
        }
        return $out;
    }

    /**
     * 生成函数桩片段并修补运行时主调用行以暴露 $run/$prog/$pad。
     *
     * @return array{php:string,groups:string,globalStubs:string,delegate:string,hasNs:bool}|null
     */
    public static function prepare(string $artPhp, array $program, string $src, string $uid): ?array
    {
        if (empty($program['funcs']) || !is_array($program['funcs'])) {
            return null;
        }
        $collected = self::collect($src);
        $byNs = [];
        foreach ($collected as $f) {
            if (!isset($program['funcs'][$f['key']])) {
                continue;
            }
            // 内建函数同名保护：原生已存在则不生成桩
            if (function_exists($f['key'])) {
                $rf = new ReflectionFunction($f['key']);
                if ($rf->isInternal()) {
                    continue;
                }
            }
            $byNs[$f['ns']][] = $f;
        }
        if ($byNs === []) {
            return null;
        }

        $bodyArt = preg_replace('/^\s*<\?php/i', '', $artPhp, 1);
        $mainCallRe = '/\$__vmv=\[\];((?:if\(array_key_exists\(\'argv\',\$GLOBALS\)\)\{[^}]*\})?)\$([^\s(\[;]+)\(\$([^\s(\[;]+)\[\'main\'\]/';
        if (!preg_match($mainCallRe, $bodyArt, $m)) {
            return null;
        }
        $runVar = $m[2];
        $pVar = $m[3];
        $padVar = '';
        if (preg_match('/\$([A-Za-z_\x80-\xff][^\s=]*)=function\(\$spec,\$args\)use\(&/', $bodyArt, $pm)) {
            $padVar = $pm[1];
        }
        $bodyArt = preg_replace_callback(
            '/\$__vmv=\[\];((?:if\(array_key_exists\(\'argv\',\$GLOBALS\)\)\{[^}]*\})?)\$'
                . preg_quote($runVar, '/') . '\(\$' . preg_quote($pVar, '/') . "\['main'\]/",
            static function (array $mm) use ($runVar, $pVar, $uid, $padVar): string {
                $padExp = $padVar !== '' ? "\$GLOBALS['__awa_fnpad_{$uid}']=\$" . $padVar . ';' : '';
                return $padExp
                    . "\$GLOBALS['__awa_fnrun_{$uid}']=\$" . $runVar
                    . ";\$GLOBALS['__awa_fnprog_{$uid}']=\$" . $pVar
                    . ";\$__vmv=[];" . $mm[1] . '$' . $runVar . '($' . $pVar . "['main']";
            },
            $bodyArt,
            1
        );

        $mkStub = static function (array $f) use ($uid): string {
            $pre = ' $__va = func_get_args();';
            foreach ($f['bindRefs'] as $idx => $var) {
                $pre .= ' $__va[' . (int) $idx . '] = &' . $var . ';';
            }
            // 引用返回桩必须把返回值经引用绑定接到中间变量再 return 变量；
            // 直接 return 另一个函数调用会丢引用并触发 Only variables 引用 Notice。
            if (!empty($f['refRet'])) {
                $retCode = '$__vr = &\\__awa_vmfn_' . $uid
                    . '(' . var_export($f['key'], true) . ', $__va); return $__vr;';
            } else {
                $retCode = $f['ret'] . '\\__awa_vmfn_' . $uid
                    . '(' . var_export($f['key'], true) . ', $__va);';
            }
            return 'if (!\function_exists(' . var_export($f['key'], true) . ')) { '
                . $f['sig'] . ' {' . trim($pre) . ' ' . $retCode . ' } }';
        };

        $groups = '';
        $globalStubs = '';
        $hasNs = false;
        ksort($byNs, SORT_STRING);
        foreach ($byNs as $ns => $list) {
            $chunk = '';
            foreach ($list as $f) {
                $chunk .= $mkStub($f) . "\n";
            }
            if ($ns === '') {
                $globalStubs .= $chunk;
            } else {
                $hasNs = true;
                $groups .= 'namespace ' . $ns . " {\n" . $chunk . "}\n";
            }
        }
        $refKeys = [];
        foreach ($byNs as $list) {
            foreach ($list as $f) {
                if (!empty($f['refRet'])) { $refKeys[] = $f['key']; }
            }
        }
        $delegate = self::delegateFn($uid, $refKeys);
        return [
            'php'         => $bodyArt,
            'groups'      => $groups,
            'globalStubs' => $globalStubs,
            'delegate'    => $delegate,
            'hasNs'       => $hasNs,
        ];
    }

    /** 全局委托函数（每个产物唯一名称，经 $GLOBALS 定位所属产物的运行期闭包）。 */
    public static function delegateFn(string $uid, array $refKeys = []): string
    {
        $refArr = var_export(array_values($refKeys), true);
        return <<<PHP
function &__awa_vmfn_{$uid}(string \$fk, array \$args)
{
    static \$__REFK__ = {$refArr};
    \$run = \$GLOBALS['__awa_fnrun_{$uid}'] ?? null;
    \$prog = \$GLOBALS['__awa_fnprog_{$uid}'] ?? null;
    if (\$run === null || \$prog === null) { return null; }
    \$seg = \$prog['funcs'][\$fk] ?? null;
    if (\$seg === null) { return null; }
    \$spec = \$prog['funcParams'][\$fk] ?? [];
    \$et = \$prog['funcET'][\$fk] ?? null;
    if (is_array(\$spec) && \$spec !== []) {
        \$n = count(\$spec);
        \$variadic = ((int) (\$spec[\$n - 1][2] ?? 0) & 2) === 2;
        if (!\$variadic && count(\$args) > \$n) { \$args = array_slice(\$args, 0, \$n); }
        \$pad = \$GLOBALS['__awa_fnpad_{$uid}'] ?? null;
        if (\$pad !== null) { \$args = \$pad(\$spec, \$args); }
    }
    \$vv = [];
    \$r = \$run(\$seg, \$vv, null, \$args, false, \$et);
    if (is_array(\$spec)) {
        foreach (\$spec as \$i => \$p) {
            if (((int) (\$p[2] ?? 0) & 1) !== 1) { continue; }
            if (!array_key_exists(\$i, \$args)) { continue; }
            \$slot = (string) (\$p[0] ?? '');
            if (\$slot !== '' && array_key_exists(\$slot, \$vv)) { \$args[\$i] = \$vv[\$slot]; }
        }
    }
    if (in_array(\$fk, \$__REFK__, true)) {
        // 帧内 return 桥把 \$vv["\x01rr"] 重绑为返回左值的引用；直接按引用交还该槽位
        if (!array_key_exists("\\x01rr", \$vv)) { \$vv["\\x01rr"] = null; }
        return \$vv["\\x01rr"];
    }
    return \$r;
}
PHP;
    }

    /**
     * 供不含类桩的普通 VM 产物直接组装完整 PHP 文本。
     */
    public static function wrapPlain(string $artPhp, array $program, string $src, string $uid): string
    {
        $prep = self::prepare($artPhp, $program, $src, $uid);
        if ($prep === null) {
            return $artPhp;
        }
        $tail = $prep['globalStubs'] . $prep['delegate'] . "\n" . $prep['php'] . "\n";
        if ($prep['hasNs']) {
            return "<?php\n" . $prep['groups'] . "\nnamespace {\n" . $tail . "}\n";
        }
        return "<?php\n" . $tail;
    }
}
