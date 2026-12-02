<?php
/**
 * 表达式求值器（ExprEval，v1.3.3）
 *
 * 目的：把构建期最后三处 `eval` 彻底去掉，让"零 eval 构建"名副其实。
 *
 * 背景（为什么必须去掉）：
 *   - `LogicRewriter::verifyExpr()` 过去用 `@eval('return ' . $code)` 对**用户源码
 *     片段**求值，等于把用户上传的 token 送进 PHP 编译器。在线混淆服务里，
 *     这就是一个免费的 webshell 注入器 —— 与 v1.2.8 在 ConstFolder 里移除 eval
 *     的动机完全相同（那一轮只清了常量折叠，漏了逻辑变换层与恒等式层）。
 *   - `IdentityExpr::verify()` 同样用 eval 复核"生成的恒等表达式是否等于原值"。
 *
 * 本类的做法：**自己解析 token，自己算值**。所有运算都落在 PHP 原生运算符与
 * 原生纯函数上（不是自己实现的算术），因此类型 juggling、字符串/数字比较、
 * 溢出、负数取模等语义天然与 PHP 逐字节一致。
 *
 * 安全铁律（绝不执行用户代码）：
 *   - 只支持字面量、变量（来自内部 env）、白名单纯函数、一元/二元/三元运算；
 *   - 函数名不在白名单 → 直接判定"无法求值"，绝不调用；
 *   - `__awaS<n>()` 形态的标记函数是**内部占位符**（LogicRewriter 用它把用户
 *     片段参数化），只从 env 取值，不落到任何真实函数；
 *   - 永不 eval、永不 include、永不碰超全局、无副作用、无输出。
 *
 * 与 ConstEval 的分工：
 *   - ConstEval 是"常量折叠"用的**保守**求值器：只认标量、函数白名单极窄，
 *     遇到数组/对象/未初始化变量一律放弃——目的是尽量少折叠、保留混淆形态；
 *   - ExprEval 是"校验"用的求值器：覆盖面更宽（支持数组字面量、三元、
 *     更多纯函数），目的是**尽可能多地验证等价性**，而不是折叠产物。
 *   两者互不影响，ConstEval 的行为在本版本完全不变。
 */

declare(strict_types=1);

require_once __DIR__ . '/../Parser.php';
require_once __DIR__ . '/PhpLiteral.php';

final class ExprEval
{
    /**
     * 运算符优先级（数值越大越紧）。严格对齐 PHP 手册的优先级表（高→低）：
     *   `**` > 一元(`! ~ - +` 与类型转换) > `* / %` > `+ -` > `<< >>` > `.`
     *   > `< <= > >=` > `== != === !== <> <=>` > `&` > `^` > `|` > `&&` > `||`
     *   > `??` > 三元 > 赋值 > `and` > `xor` > `or`
     *
     * 几个易错点（均为本机 PHP 8.3 实测确认）：
     *   - `.` 的优先级**低于** `+ -` 与 `<< >>`（PHP 8.0 起调整过）：
     *     `"1" . 2 + 3` === "15"，`"1" . 2 << 3` === "116"；
     *   - `< <= > >=` 的优先级**高于** `== !=`（PHP 8.0 起）：
     *     `0 == 1 < 2` === false（即 `0 == (1 < 2)`）；
     *   - `xor` 优先级**低于** `??`：`false xor null ?? false` === false；
     *   - `??` 右结合，且优先级高于三元：`null ?? false ? "T" : "F"` === "F"。
     */
    private const PREC = [
        'xor' => 5,
        '??' => 10,
        '||' => 20,
        '&&' => 30,
        '|' => 34,
        '^' => 36,
        '&' => 38,
        '==' => 40, '!=' => 40, '===' => 40, '!==' => 40, '<>' => 40, '<=>' => 40,
        '<' => 41, '<=' => 41, '>' => 41, '>=' => 41,
        '.' => 45,
        '<<' => 50, '>>' => 50,
        '+' => 60, '-' => 60,
        '*' => 70, '/' => 70, '%' => 70,
        '**' => 90,
    ];

    /** 右结合运算符。 */
    private const RIGHT_ASSOC = ['**' => true, '??' => true];

    /**
     * 白名单纯函数 => [最少参数, 最多参数]。
     * 全部无副作用、结果只由参数决定，且不会抛致命错误。
     */
    private const FN_SPEC = [
        'strlen' => [1, 1], 'md5' => [1, 1], 'sha1' => [1, 1], 'crc32' => [1, 1],
        'base64_decode' => [1, 2], 'base64_encode' => [1, 1],
        'hex2bin' => [1, 1], 'bin2hex' => [1, 1],
        'str_rot13' => [1, 1], 'strrev' => [1, 1],
        'strtoupper' => [1, 1], 'strtolower' => [1, 1],
        'ord' => [1, 1], 'chr' => [1, 1],
        'hexdec' => [1, 1], 'bindec' => [1, 1],
        'dechex' => [1, 1], 'decbin' => [1, 1],
        'abs' => [1, 1], 'intdiv' => [2, 2],
        'substr' => [2, 3], 'str_repeat' => [2, 2],
        'strval' => [1, 1], 'intval' => [1, 2], 'floatval' => [1, 1],
        'trim' => [1, 2], 'ltrim' => [1, 2], 'rtrim' => [1, 2],
        'in_array' => [2, 3], 'count' => [1, 1],
        'is_int' => [1, 1], 'is_string' => [1, 1], 'is_bool' => [1, 1],
        'is_float' => [1, 1], 'is_array' => [1, 1], 'is_null' => [1, 1],
        'max' => [1, 8], 'min' => [1, 8],
    ];

    /** 可求值的 PHP 内置常量（只读、无副作用）。 */
    private const CONST_ALLOW = [
        'PHP_INT_MAX', 'PHP_INT_MIN', 'PHP_INT_SIZE',
        'PHP_VERSION', 'PHP_VERSION_ID', 'PHP_MAJOR_VERSION',
        'PHP_MINOR_VERSION', 'PHP_RELEASE_VERSION',
        'PHP_OS', 'PHP_OS_FAMILY', 'PHP_EOL', 'PHP_SAPI',
        'PHP_FLOAT_EPSILON', 'PHP_FLOAT_MAX', 'PHP_FLOAT_MIN', 'PHP_FLOAT_DIG',
        'PHP_FLOAT_MIN_10_EXP', 'PHP_FLOAT_MAX_10_EXP',
        'DIRECTORY_SEPARATOR', 'E_ALL', 'E_ERROR', 'E_WARNING', 'E_NOTICE',
        'SORT_REGULAR', 'SORT_NUMERIC', 'SORT_STRING',
        // 特殊浮点常量：NAN / INF。
        // NAN 的比较语义特殊（NAN == NAN 为 false、NAN !== NAN 为 true），
        // 但这些语义由原生运算符保证，此处只需提供常量本身。
        'NAN', 'INF',
    ];

    /** 内部参数化标记函数的名称前缀（LogicRewriter 用）。 */
    private const MARK_PREFIX = '__awas';

    private const MAX_DEPTH = 64;
    private const MAX_STR = 1 << 20;

    // =====================================================================
    // 公开入口
    // =====================================================================

    /**
     * 解析并求值一个表达式。
     *
     * @param string $code 表达式源码（不含 <?php）
     * @param array<string,mixed> $env 变量名(不带$) => 值；另有内部标记函数名 => 值
     * @return array{0:bool,1:mixed} [是否成功, 值]；失败时值为 null
     */
    public static function evalExpr(string $code, array $env = []): array
    {
        $ast = self::parse($code);
        if ($ast === null) {
            return [false, null];
        }
        return self::evalAst($ast, $env);
    }

    /**
     * 只解析，不求值。返回 AST（数组）；无法解析返回 null。
     */
    public static function parse(string $code): ?array
    {
        $tokens = Parser::tokenize('<?php ' . $code);
        $out = [];
        foreach ($tokens as $t) {
            if (is_array($t) && $t[0] === T_OPEN_TAG) {
                continue;
            }
            $out[] = $t;
        }
        $p = 0;
        $ast = self::parseExpr($out, $p, 0);
        if ($ast === null) {
            return null;
        }
        $p = self::skipWs($out, $p);
        if ($p !== count($out)) {
            return null; // 有残留 → 不是单个表达式
        }
        return $ast;
    }

    /**
     * 求值一棵 AST。
     *
     * @param array $ast
     * @param array<string,mixed> $env
     * @return array{0:bool,1:mixed}
     */
    public static function evalAst(array $ast, array $env = []): array
    {
        try {
            $v = self::ev($ast, $env, 0);
        } catch (Throwable) {
            return [false, null];
        }
        return [true, $v];
    }

    // =====================================================================
    // 解析
    // =====================================================================

    /** @return array|null */
    private static function parseExpr(array $t, int &$p, int $minPrec): ?array
    {
        $left = self::parseUnary($t, $p);
        if ($left === null) {
            return null;
        }
        while (true) {
            $q = self::skipWs($t, $p);
            $op = self::opAt($t, $q);
            if ($op === null) {
                break;
            }
            [$txt, $len, $prec] = $op;
            if ($prec < $minPrec) {
                break;
            }
            // 三元运算符：右结合，且要求 cond 已是布尔上下文之外的完整表达式
            if ($txt === '?') {
                $p = $q + $len;
                $then = self::parseExpr($t, $p, 0);
                if ($then === null) {
                    return null;
                }
                $p = self::skipWs($t, $p);
                if (($t[$p] ?? null) === null || Parser::text($t[$p]) !== ':') {
                    return null;
                }
                $p++;
                $else = self::parseExpr($t, $p, 0);
                if ($else === null) {
                    return null;
                }
                $left = ['c', $left, $then, $else];
                continue;
            }
            $p = $q + $len;
            $rightAssoc = isset(self::RIGHT_ASSOC[$txt]);
            $right = self::parseExpr($t, $p, $rightAssoc ? $prec : $prec + 1);
            if ($right === null) {
                return null;
            }
            $left = ['o', $txt, $left, $right];
        }
        return $left;
    }

    /** 一元运算 / 类型转换 / 基本字面量 */
    private static function parseUnary(array $t, int &$p): ?array
    {
        $p = self::skipWs($t, $p);
        if ($p >= count($t)) {
            return null;
        }
        $txt = Parser::text($t[$p]);

        if ($txt === '!' || $txt === '~' || $txt === '-' || $txt === '+' || $txt === '@') {
            $p++;
            // 一元操作数的结合强度：** 优先于一元负号**（PHP: -2 ** 2 === -4），
            // 因此操作数下限取 '**' 的优先级（90），其余二元运算符都在其下，
            // 会被正确排除在操作数之外（-2 * 3 === (-2) * 3）。
            $e = self::parseExpr($t, $p, self::PREC['**']);
            if ($e === null) {
                return null;
            }
            return ['u', $txt, $e];
        }

        // 类型转换：(int) / (string) / (bool) / (float) / (array)
        // 注意：tokenizer 已把 cast 整体词法化成 T_INT_CAST 等 token，
        // 其文本是 "(int)"，因此不能靠 txt === '(' 判断——必须让 cast 解析器
        // 优先识别这些 token，否则类型转换一律解析失败。
        $cast = self::tryParseCast($t, $p);
        if ($cast !== null) {
            return $cast;
        }

        return self::parsePrimary($t, $p);
    }

    /**
     * 类型转换。
     *
     * PHP 的 tokenizer 把 `(int)` / `(float)` / `(string)` / `(bool)` / `(array)`
     * **整体**词法化成 T_INT_CAST / T_DOUBLE_CAST / T_STRING_CAST / T_BOOL_CAST /
     * T_ARRAY_CAST —— 不是 '(' + T_STRING + ')'。因此这里优先认这些 token；
     * 只有在遇到字面 '(' 时才尝试手写匹配（兼容 tokenizer 行为不一致的边缘环境）。
     */
    private static function tryParseCast(array $t, int &$p): ?array
    {
        $tok = $t[$p] ?? null;
        if (is_array($tok)) {
            $map = [
                T_INT_CAST => 'int', T_DOUBLE_CAST => 'float', T_STRING_CAST => 'string',
                T_BOOL_CAST => 'bool', T_ARRAY_CAST => 'array',
            ];
            if (isset($map[$tok[0]])) {
                $p++;
                // cast 与 ++/-- 同级（PHP 手册的"一元"档）：
                //   `**`  比 cast **紧** → (int) 2.5 ** 10 === (int)(2.5 ** 10) === 9536
                //   `.` `^` `|` `&` 比 cast **松** → (string) PHP_INT_MAX ^ "" === ""
                //                                        （若是 (string)(PHP_INT_MAX ^ "") 会 TypeError）
                // 因此操作数下限取 '**' 那一档：只吃 `**` 链，
                // 更松的运算符留给外层。
                $e = self::parseExpr($t, $p, self::PREC['**']);
                if ($e === null) {
                    return null;
                }
                return ['cast', $map[$tok[0]], $e];
            }
            return null;
        }
        // 兼容路径：'(' + 类型名 + ')'（部分环境 tokenizer 不合并 cast token）
        // 只有当前 token 确实是 '(' 时才尝试；否则原样返回，交回主解析路径。
        if (!is_string($tok) || $tok !== '(') {
            return null;
        }
        $save = $p;
        $p++; // '('
        $p = self::skipWs($t, $p);
        $type = strtolower(Parser::text($t[$p] ?? null));
        $map = [
            'int' => 'int', 'integer' => 'int',
            'float' => 'float', 'double' => 'float', 'real' => 'float',
            'string' => 'string', 'bool' => 'bool', 'boolean' => 'bool',
            'array' => 'array',
        ];
        if (!isset($map[$type])) {
            $p = $save;
            return null;
        }
        $p++;
        $p = self::skipWs($t, $p);
        if (($t[$p] ?? null) === null || Parser::text($t[$p]) !== ')') {
            $p = $save;
            return null;
        }
        $p++;
        $e = self::parseExpr($t, $p, self::PREC['**']);
        if ($e === null) {
            $p = $save;
            return null;
        }
        return ['cast', $map[$type], $e];
    }

    /** @return array|null */
    private static function parsePrimary(array $t, int &$p): ?array
    {
        $p = self::skipWs($t, $p);
        if ($p >= count($t)) {
            return null;
        }
        $tok = $t[$p];
        $txt = Parser::text($tok);

        // 括号子表达式
        if ($txt === '(') {
            $p++;
            $e = self::parseExpr($t, $p, 0);
            if ($e === null) {
                return null;
            }
            $p = self::skipWs($t, $p);
            if (($t[$p] ?? null) === null || Parser::text($t[$p]) !== ')') {
                return null;
            }
            $p++;
            return $e;
        }

        // 数组字面量：只支持 [...] 形式（元素为任意可求值表达式）
        if ($txt === '[') {
            $p++;
            $items = [];
            $p = self::skipWs($t, $p);
            if (($t[$p] ?? null) !== null && Parser::text($t[$p]) === ']') {
                $p++;
                return ['arr', $items];
            }
            while (true) {
                $e = self::parseExpr($t, $p, 0);
                if ($e === null) {
                    return null;
                }
                $items[] = $e;
                $p = self::skipWs($t, $p);
                $sep = $t[$p] ?? null;
                if ($sep === null) {
                    return null;
                }
                if (Parser::text($sep) === ',') {
                    $p++;
                    continue;
                }
                if (Parser::text($sep) === ']') {
                    $p++;
                    break;
                }
                return null;
            }
            return ['arr', $items];
        }

        // 数字字面量
        if (is_array($tok) && ($tok[0] === T_LNUMBER || $tok[0] === T_DNUMBER)) {
            $p++;
            $v = self::numVal($txt);
            return $v === null ? null : ['n', $v];
        }

        // 字符串字面量（插值串无法静态求值 → 放弃）
        if (is_array($tok) && $tok[0] === T_CONSTANT_ENCAPSED_STRING) {
            $p++;
            $v = PhpLiteral::decode($txt);
            return $v === null ? null : ['s', $v];
        }

        // 变量
        if (is_array($tok) && $tok[0] === T_VARIABLE) {
            $p++;
            return ['v', substr((string) $tok[1], 1)];
        }

        // T_STRING：true / false / null / 常量 / 函数调用
        if (is_array($tok) && $tok[0] === T_STRING) {
            $name = (string) $tok[1];
            $low = strtolower($name);
            if ($low === 'true') {
                $p++;
                return ['b', true];
            }
            if ($low === 'false') {
                $p++;
                return ['b', false];
            }
            if ($low === 'null') {
                $p++;
                return ['z'];
            }
            // 内部参数化标记函数
            if (self::isMarker($name)) {
                $p++;
                $args = self::parseArgs($t, $p);
                if ($args === null) {
                    return null;
                }
                return ['f', $name, $args];
            }
            if (isset(self::FN_SPEC[strtolower($name)])) {
                $p++;
                $args = self::parseArgs($t, $p);
                if ($args === null) {
                    return null;
                }
                return ['f', strtolower($name), $args];
            }
            if (in_array($name, self::CONST_ALLOW, true)) {
                $p++;
                return ['k', $name];
            }
            return null; // 未知函数/常量 → 无法求值
        }

        return null;
    }

    /** 解析调用实参（调用名已被消费）。 */
    private static function parseArgs(array $t, int &$p): ?array
    {
        $p = self::skipWs($t, $p);
        if (($t[$p] ?? null) === null || Parser::text($t[$p]) !== '(') {
            return null;
        }
        $p++;
        $args = [];
        $p = self::skipWs($t, $p);
        if (($t[$p] ?? null) !== null && Parser::text($t[$p]) === ')') {
            $p++;
            return $args;
        }
        while (true) {
            $e = self::parseExpr($t, $p, 0);
            if ($e === null) {
                return null;
            }
            $args[] = $e;
            $p = self::skipWs($t, $p);
            $sep = $t[$p] ?? null;
            if ($sep === null) {
                return null;
            }
            if (Parser::text($sep) === ',') {
                $p++;
                continue;
            }
            if (Parser::text($sep) === ')') {
                $p++;
                break;
            }
            return null;
        }
        return $args;
    }

    private static function isMarker(string $name): bool
    {
        return strncmp(strtolower($name), self::MARK_PREFIX, strlen(self::MARK_PREFIX)) === 0;
    }

    /**
     * 识别位置 $p 处的运算符，返回 [文本, 占 token 数, 优先级]。
     */
    private static function opAt(array $t, int $p): ?array
    {
        $n = count($t);
        if ($p >= $n) {
            return null;
        }
        $tok = $t[$p];
        if (is_array($tok)) {
            $map = [
                T_IS_EQUAL => '==', T_IS_NOT_EQUAL => '!=', T_IS_IDENTICAL => '===',
                T_IS_NOT_IDENTICAL => '!==', T_IS_SMALLER_OR_EQUAL => '<=',
                T_IS_GREATER_OR_EQUAL => '>=', T_SPACESHIP => '<=>',
                T_BOOLEAN_AND => '&&', T_BOOLEAN_OR => '||', T_LOGICAL_AND => '&&',
                T_LOGICAL_OR => '||', T_LOGICAL_XOR => 'xor', T_COALESCE => '??',
                T_SL => '<<', T_SR => '>>', T_POW => '**',
            ];
            $id = $tok[0];
            if (isset($map[$id])) {
                return [$map[$id], 1, self::PREC[$map[$id]]];
            }
            // PHP 8.1 起 `&` 被拆成两种 token（& 紧跟变量 / 不紧跟）。
            // 在**表达式**上下文里 `A & B` 只可能是按位与（引用只出现在
            // `=&` / `f(&$x)` / `&$this` 等位置，那些不是纯表达式）。
            if ((defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG')
                    && $id === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
                || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG')
                    && $id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                return ['&', 1, self::PREC['&']];
            }
            return null;
        }
        // 字符 token：先试双字符
        if ($p + 1 < $n && !is_array($t[$p + 1])) {
            $two = Parser::text($t[$p]) . Parser::text($t[$p + 1]);
            if (isset(self::PREC[$two])) {
                return [$two, 2, self::PREC[$two]];
            }
        }
        $one = Parser::text($tok);
        if (isset(self::PREC[$one])) {
            return [$one, 1, self::PREC[$one]];
        }
        if ($one === '?') {
            return ['?', 1, 0];
        }
        return null;
    }

    private static function skipWs(array $t, int $p): int
    {
        $n = count($t);
        for (; $p < $n; $p++) {
            if (is_array($t[$p]) && in_array($t[$p][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $p;
        }
        return $p;
    }

    // =====================================================================
    // 求值
    // =====================================================================

    /** @return mixed 求值结果；无法求值抛异常（由 evalAst 捕获） */
    private static function ev(array $node, array $env, int $depth)
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('too deep');
        }
        $kind = $node[0];
        switch ($kind) {
            case 'n':
            case 's':
            case 'b':
                return $node[1];
            case 'z':
                return null;
            case 'k':
                return defined($node[1]) ? constant($node[1]) : null;
            case 'v':
                $name = $node[1];
                if (!array_key_exists($name, $env)) {
                    throw new RuntimeException('undefined var');
                }
                return $env[$name];
            case 'arr':
                $out = [];
                foreach ($node[1] as $e) {
                    $out[] = self::ev($e, $env, $depth + 1);
                }
                return $out;
            case 'u':
                return self::evUnary($node, $env, $depth);
            case 'cast':
                return self::evCast($node, $env, $depth);
            case 'o':
                return self::evBinary($node, $env, $depth);
            case 'c':
                $cond = self::ev($node[1], $env, $depth + 1);
                return $cond ? self::ev($node[2], $env, $depth + 1) : self::ev($node[3], $env, $depth + 1);
            case 'f':
                return self::evCall($node, $env, $depth);
        }
        throw new RuntimeException('bad node');
    }

    private static function evUnary(array $node, array $env, int $depth): mixed
    {
        $op = $node[1];
        $v = self::ev($node[2], $env, $depth + 1);
        switch ($op) {
            case '!':
                return !$v;
            case '-':
                if (!is_int($v) && !is_float($v)) {
                    throw new RuntimeException('bad operand');
                }
                return -$v;
            case '+':
                if (!is_int($v) && !is_float($v)) {
                    throw new RuntimeException('bad operand');
                }
                return +$v;
            case '~':
                if (!is_int($v)) {
                    throw new RuntimeException('bad operand');
                }
                return ~$v;
            case '@':
                // 错误抑制符：语义上不影响值
                return $v;
        }
        throw new RuntimeException('bad unary');
    }

    private static function evCast(array $node, array $env, int $depth): mixed
    {
        $type = $node[1];
        $v = self::ev($node[2], $env, $depth + 1);
        switch ($type) {
            case 'int':
                return (int) $v;
            case 'float':
                return (float) $v;
            case 'string':
                return (string) $v;
            case 'bool':
                return (bool) $v;
            case 'array':
                if (is_array($v)) {
                    return $v;
                }
                if ($v === null) {
                    return [];
                }
                return [$v];
        }
        throw new RuntimeException('bad cast');
    }

    private static function evBinary(array $node, array $env, int $depth): mixed
    {
        $op = $node[1];
        // 短路运算符：右支在左支决定结果时**不求值**（与 PHP 一致）
        if ($op === '&&' || $op === '||') {
            $l = self::ev($node[2], $env, $depth + 1);
            if ($op === '&&' && !$l) {
                return false;
            }
            if ($op === '||' && $l) {
                return true;
            }
            $r = self::ev($node[3], $env, $depth + 1);
            return (bool) $r;
        }
        // `??`：左值存在且非 null 时不求值右支。
        // 左操作数是未定义变量时，PHP 的 ?? 同样不报 notice——
        // 这里左支求值失败即视为"未定义"，直接取右支。
        if ($op === '??') {
            try {
                $a = self::ev($node[2], $env, $depth + 1);
            } catch (RuntimeException $e) {
                if (strpos($e->getMessage(), 'undefined') !== 0) {
                    throw $e;
                }
                $a = null;
            }
            if ($a !== null) {
                return $a;
            }
            return self::ev($node[3], $env, $depth + 1);
        }
        $a = self::ev($node[2], $env, $depth + 1);
        $b = self::ev($node[3], $env, $depth + 1);
        // PHP 8 的算术运算：数字字符串自动转数值参与计算（"10" + 1 === 11），
        // 非数字字符串则抛 TypeError（"abc" + 1 → Unsupported operand types）。
        // 原生 PHP 运算符自己不做这层转换，必须显式处理，否则要么抛错、
        // 要么算出与 PHP 不同的结果。
        if ($op === '+' || $op === '-' || $op === '*' || $op === '/' || $op === '%') {
            $a = self::arithOperand($a, $op);
            $b = self::arithOperand($b, $op);
        }
        switch ($op) {
            case 'xor':
                // PHP 的 xor 是**逻辑异或**：两边先各自转 bool，再比较是否不同。
                return (bool) $a !== (bool) $b;
            case '+':
                return $a + $b;
            case '-':
                return $a - $b;
            case '*':
                return $a * $b;
            case '/':
                if ($b == 0) {
                    throw new RuntimeException('div by zero');
                }
                return $a / $b;
            case '%':
                // PHP 8 的 % 只接受 int 操作数（float 会抛 TypeError），
                // 且结果符号跟随**被除数**（-7 % 2 === -1）。
                // 直接用原生运算符，语义与 PHP 逐位一致；非 int 操作数按 PHP 8
                // 的 TypeError 处理成"无法求值"，绝不臆造一个错值。
                if (!is_int($a) || !is_int($b)) {
                    throw new RuntimeException('bad operand');
                }
                if ($b === 0) {
                    throw new RuntimeException('mod by zero');
                }
                return $a % $b;
            case '**':
                // PHP 8：数字字符串按数值参与运算（"10" ** 2 === 100），
                // 非数字字符串抛 TypeError。
                if (is_string($a) || is_string($b)) {
                    if (is_string($a) && !is_numeric($a)) {
                        throw new RuntimeException('unsupported operand types');
                    }
                    if (is_string($b) && !is_numeric($b)) {
                        throw new RuntimeException('unsupported operand types');
                    }
                    $a = is_string($a) ? self::numericStr($a) : $a;
                    $b = is_string($b) ? self::numericStr($b) : $b;
                }
                return $a ** $b;
            case '.':
                $r = (string) $a . (string) $b;
                if (strlen($r) > self::MAX_STR) {
                    throw new RuntimeException('string too long');
                }
                return $r;
            case '<<':
                if (!is_int($a) || !is_int($b) || $b < 0 || $b > 62) {
                    throw new RuntimeException('bad shift');
                }
                return $a << $b;
            case '>>':
                if (!is_int($a) || !is_int($b) || $b < 0 || $b > 62) {
                    throw new RuntimeException('bad shift');
                }
                return $a >> $b;
            case '&':
                return self::bitOp($a, $b, '&');
            case '|':
                return self::bitOp($a, $b, '|');
            case '^':
                return self::bitOp($a, $b, '^');
            case '==':
                return $a == $b;
            case '!=':
                return $a != $b;
            case '===':
                return $a === $b;
            case '!==':
                return $a !== $b;
            case '<>':
                return $a <> $b;
            case '<':
                return $a < $b;
            case '<=':
                return $a <= $b;
            case '>':
                return $a > $b;
            case '>=':
                return $a >= $b;
            case '<=>':
                return $a <=> $b;
        }
        throw new RuntimeException('bad operator');
    }

    /**
     * 位运算 `&` / `|` / `^`。
     *
     * PHP 的规则（本机 PHP 8.3 实测确认，三条缺一不可）：
     *   1. **两边都是字符串** → 逐字符位运算，结果为字符串
     *        （长度规则各运算符不同，见 bitOpString 的说明）：
     *        "b" & "10" === " "（'b'&'1'=0x62&0x31=0x20）
     *        "ab" & "cd" === "a`"，"a" | "" === "a"
     *      —— 绝不是"先转 int 再位运算"，那是完全不同的语义。
     *   2. **一边字符串一边数字** → 数字字符串按数值参与运算，
     *        非数字字符串抛 TypeError（PHP 8 明确禁止）：
     *        5 | "10" === 15（"10" 是数字字符串 → 转 int）
     *        5 & "b" → TypeError: Unsupported operand types: int & string
     *   3. **两边都是数字** → 整数位运算（float 先截断为 int）：
     *        5.5 & 3 === 1
     */
    private static function bitOp(mixed $a, mixed $b, string $op): int|string
    {
        $aStr = is_string($a);
        $bStr = is_string($b);
        if ($aStr && $bStr) {
            return self::bitOpString($a, $b, $op);
        }
        if ($aStr !== $bStr) {
            // 一边字符串一边数字：PHP 8 抛 TypeError。
            // 数字字符串（is_numeric）算数字，非数字字符串算字符串。
            $strIsNumeric = $aStr ? is_numeric($a) : is_numeric($b);
            if (!$strIsNumeric) {
                throw new RuntimeException('unsupported operand types');
            }
        }
        // 两边都是数字：float 先截断为 int（PHP 的位运算语义）
        $ia = (int) $a;
        $ib = (int) $b;
        return match ($op) {
            '&' => $ia & $ib,
            '|' => $ia | $ib,
            default => $ia ^ $ib,
        };
    }

    /**
     * 字符串位运算：逐字符按位运算。
     *
     * 三个运算符的长度规则**各不相同**（PHP 手册未明说，本机 PHP 8.3
     * 穷举实测确认，漏掉任何一条都会算错）：
     *   `&` 与 `^` → 长度取**较短者**（超出部分直接丢弃）：
     *       "abc" & "d" === "`"，"ab" ^ "c" === "\x02"，"abc" & "" === ""
     *   `|`       → 长度取**较长者**（短的按 "\0" 补位）：
     *       "abc" | "d" === "ebc"，"ab" | "c" === "cb"，"a" | "" === "a"
     *
     * 字符运算本身是逐字节的：'a'&'d' = 0x61&0x64 = 0x60 = '`'，
     * 'a'|'d' = 0x65 = 'e'（长的那头），'a'^'c' = 0x02。
     */
    private static function bitOpString(string $a, string $b, string $op): string
    {
        $la = strlen($a);
        $lb = strlen($b);
        if ($la === 0 || $lb === 0) {
            // 任一侧为空：& 与 ^ 结果为空；| 结果为另一侧（逐字节 |0 等于原值）
            return $op === '|' ? ($la === 0 ? $b : $a) : '';
        }
        // `&` / `^` 取较短长度；`|` 取较长长度（短的补 \0）
        $len = $op === '|' ? max($la, $lb) : min($la, $lb);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $ca = $i < $la ? ord($a[$i]) : 0;
            $cb = $i < $lb ? ord($b[$i]) : 0;
            $r = match ($op) {
                '&' => $ca & $cb,
                '|' => $ca | $cb,
                default => $ca ^ $cb,
            };
            $out .= chr($r);
        }
        return $out;
    }

    /**
     * 算术运算的操作数归一（对齐 PHP 8 的算术转换规则）：
     *   - 数字字符串 → 数值（"10" + 1 === 11）
     *   - bool       → int（true + false === 1，true + 1 === 2）
     *   - 非数字字符串 / 数组 / 对象 → PHP 8 抛 TypeError
     */
    private static function arithOperand(mixed $v, string $op): mixed
    {
        if (is_string($v)) {
            if (!is_numeric($v)) {
                throw new RuntimeException('unsupported operand types');
            }
            return self::numericStr($v);
        }
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        throw new RuntimeException('unsupported operand types');
    }

    /**
     * 数字字符串 → 数值。PHP 8 的数字字符串判定：可含前后空白，
     * 允许科学计数法；不是数字则抛错（由调用方处理）。
     */
    private static function numericStr(string $s): int|float
    {
        $t = trim($s);
        if (preg_match('/^[+-]?[0-9]+$/', $t) === 1) {
            return (int) $t;
        }
        return (float) $t;
    }

    private static function evCall(array $node, array $env, int $depth): mixed
    {
        $name = $node[1];
        $args = [];
        foreach ($node[2] as $a) {
            $args[] = self::ev($a, $env, $depth + 1);
        }
        // 内部参数化标记：只从 env 取值，绝不调用真实函数
        if (self::isMarker($name)) {
            if (!array_key_exists($name, $env)) {
                throw new RuntimeException('undefined marker');
            }
            return $env[$name];
        }
        if (!isset(self::FN_SPEC[$name])) {
            throw new RuntimeException('not whitelisted');
        }
        [$min, $max] = self::FN_SPEC[$name];
        if (count($args) < $min || count($args) > $max) {
            throw new RuntimeException('bad arity');
        }
        // 白名单函数全部无副作用，参数个数已校验
        $v = call_user_func_array($name, $args);
        if (is_resource($v)) {
            throw new RuntimeException('resource');
        }
        return $v;
    }

    // =====================================================================
    // 字面量
    // =====================================================================

    /**
     * 数字字面量 → 值。严格对齐 PHP：
     *   - 十进制 / 十六进制(0x) / 二进制(0b) / 八进制(0o, PHP 8.1+) / 旧式八进制(0 前缀)
     *   - 数字分隔符 `_`（PHP 7.4+）
     *   - 超出 int 范围 → float
     */
    public static function numVal(string $txt): int|float|null
    {
        $t = trim($txt);
        if ($t === '') {
            return null;
        }
        $t = str_replace('_', '', $t);
        if ($t === '') {
            return null;
        }
        $neg = false;
        if ($t[0] === '+' || $t[0] === '-') {
            $neg = $t[0] === '-';
            $t = substr($t, 1);
        }
        if ($t === '') {
            return null;
        }
        // 十六进制
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $t) === 1) {
            return self::intFromDigits(substr($t, 2), 16, $neg);
        }
        // 二进制
        if (preg_match('/^0[bB][01]+$/', $t) === 1) {
            return self::intFromDigits(substr($t, 2), 2, $neg);
        }
        // 显式八进制（PHP 8.1+）
        if (preg_match('/^0[oO][0-7]+$/', $t) === 1) {
            return self::intFromDigits(substr($t, 2), 8, $neg);
        }
        // 旧式八进制：0 前缀且全为 0-7（PHP 8 仍支持，但 08/09 是十进制）
        if (strlen($t) > 1 && $t[0] === '0' && preg_match('/^[0-7]+$/', $t) === 1) {
            return self::intFromDigits(substr($t, 1), 8, $neg);
        }
        // 十进制整数（必须先于浮点分支判定，否则 int 会被当成 float）
        if (preg_match('/^[0-9]+$/', $t) === 1) {
            return self::intFromDigits($t, 10, $neg);
        }
        // 浮点（含指数）
        if (preg_match('/^[0-9]*\.?[0-9]+([eE][+-]?[0-9]+)?$/', $t) === 1
            || preg_match('/^\.[0-9]+([eE][+-]?[0-9]+)?$/', $t) === 1) {
            $f = (float) $t;
            if (!is_finite($f)) {
                return null;
            }
            return $neg ? -$f : $f;
        }
        return null;
    }

    /** 按进制解析无符号整数；超出 int 范围转 float。 */
    private static function intFromDigits(string $digits, int $base, bool $neg): int|float
    {
        $v = 0;
        $len = strlen($digits);
        for ($i = 0; $i < $len; $i++) {
            $d = self::digitVal($digits[$i]);
            if ($d < 0 || $d >= $base) {
                return 0.0;
            }
            $v = $v * $base + $d;
            if ($v > PHP_INT_MAX) {
                // 转 float 后继续解析剩余位
                $f = (float) $v;
                for ($j = $i + 1; $j < $len; $j++) {
                    $dd = self::digitVal($digits[$j]);
                    if ($dd < 0) {
                        return 0.0;
                    }
                    $f = $f * $base + $dd;
                }
                return $neg ? -$f : $f;
            }
        }
        return $neg ? -$v : $v;
    }

    private static function digitVal(string $c): int
    {
        if ($c >= '0' && $c <= '9') {
            return ord($c) - 48;
        }
        $l = strtolower($c);
        if ($l >= 'a' && $l <= 'f') {
            return ord($l) - 87;
        }
        return -1;
    }
}
