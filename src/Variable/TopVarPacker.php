<?php
/**
 * 最外层变量内容编码（TopVarPacker）
 *
 * 目标：让"文件开头的那些变量"不再能一眼读完。
 *
 *   $config = ['name' => 'production cluster', 'key' => 'A1B2C3D4'];
 *
 * 变成
 *
 *   $config = ['name' => 'pro'.'duction '.'clu'.'ster', 'key' => 'A1B'.'2C'.'3D4'];
 *
 * 与 string 层（base64/XOR/gz 解码）的关系是**互补而非重叠**：
 *
 *   - string 层追求"明文不可见"，代价是运行时每个串一次解码调用；
 *   - 本层只做**常量拼接**，PHP 在编译期就把相邻字面量合成一个常量，
 *     运行期指令数为 0、内存占用不增加——这是"极其廉价"的含义。
 *
 *   - 它同时也是"没开 string 层"时的兜底：min 档或 --no-str 的产物里，
 *     配置串、SQL 片段、密钥表仍然是明文，一段 `'pro'.'duction'` 足以让
 *     按关键词 grep / 按行扫读的成本上一个台阶。
 *
 * 作用域：只处理**最外层**（全局作用域）里的赋值语句，函数体 / 类体 / 闭包体
 * 一律跳过——那里的字符串已经由 string 层负责，且拆分局部变量只会让产物更长。
 * 判断方式不是"猜语句"，而是先把所有 function/class 体区间标出来，区间内的
 * 字面量直接放弃；剩下的按语句（深度 0 的 `;` / `{` / `}` 切分）判断：
 *
 *   - 语句内必须出现赋值号（裸 `=` 或 `.=`）；
 *   - 字符串必须出现在赋值号**之后**（右侧）；
 *   - 紧跟 `=>` 的字符串是数组键 / match 分支键，跳过（键名保持原样更可读，
 *     且键被拆开对分析者的阻碍远小于值）。
 *
 * 安全边界（宁可不拆，绝不改炸）：
 *   - 常量表达式上下文（const / 类成员默认值 / 形参默认值 / enum case / 属性实参）
 *     走 ConstExprScan 统一判定，即使拼接本身合法也一并不碰；
 *   - 空串、单字节串、纯空白串不拆（拆了只是噪声，没有收益）；
 *   - heredoc / nowdoc / 插值串不是 T_CONSTANT_ENCAPSED_STRING，天然跳过；
 *   - 每段按单/双引号重新转义（`\`、`'`、`"`、`$`），保证运行时字节完全一致。
 *
 * 开关：--var-pack / --no-var-pack（默认开）；段数 --var-pack-segments=N（2-6）、
 * 最短长度 --var-pack-min=N。同一 salt 下拆分位置确定，产物可复现。
 */

declare(strict_types=1);

require_once __DIR__ . '/../Support/Utf8.php';

final class TopVarPacker
{
    /** 段数硬上限：再多只是让一行变长，边际收益为零 */
    private const MAX_SEGMENTS = 6;

    /** 段数下限（少于 2 段就不是"拼接"了） */
    private const MIN_SEGMENTS = 2;

    public function __construct(
        private Salt $salt,
        private Logger $logger
    ) {
    }

    /**
     * @param array<int,mixed> $tokens
     * @return array<int,mixed>
     */
    public function process(array $tokens, Config $config): array
    {
        if (!$config->get('var_pack')) {
            return $tokens;
        }
        $maxSeg = max(self::MIN_SEGMENTS, min(self::MAX_SEGMENTS, (int) $config->get('var_pack_segments', 3)));
        $minLen = max(0, (int) $config->get('var_pack_min', 3));

        $skip = ConstExprScan::safeStringIndices($tokens);
        $bodies = $this->bodyRanges($tokens);
        $assignAt = $this->assignStatements($tokens);

        $plan = [];
        foreach ($tokens as $i => $tok) {
            if (!is_array($tok) || $tok[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            if (isset($skip[$i]) || $this->inRanges($i, $bodies)) {
                continue;
            }
            // 不在任何赋值语句右侧 → 与"变量内容"无关
            $stmt = $this->stmtIdOf($tokens, $i);
            if ($stmt < 0 || !isset($assignAt[$stmt]) || $assignAt[$stmt] > $i) {
                continue;
            }
            // 数组键 / match 分支键：值才是内容，键保持原样
            if ($this->nextSignificantIsArrow($tokens, $i)) {
                continue;
            }
            $value = $this->decodeLiteral((string) $tok[1]);
            if ($value === null || strlen($value) < $minLen || trim($value) === '') {
                continue;
            }
            $expr = $this->packExpression($value, $i, $maxSeg);
            if ($expr === null) {
                continue;
            }
            $plan[$i] = $expr;
        }

        if ($plan === []) {
            return $tokens;
        }
        // 从后往前替换：前面的下标不受影响
        krsort($plan);
        foreach ($plan as $i => $expr) {
            array_splice($tokens, (int) $i, 1, $this->exprTokens($expr));
        }
        $this->logger->debug('最外层变量内容编码：' . count($plan) . ' 处字面量拆为常量拼接');
        return $tokens;
    }

    // ============================================================
    //  拆分
    // ============================================================

    /**
     * 把一个字符串值拆成 k 段常量拼接的源码表达式。
     * 返回 null 表示"这次不拆"（长度不足等）。
     */
    private function packExpression(string $value, int $idx, int $maxSeg): ?string
    {
        $len = strlen($value);
        if ($len < 2) {
            return null;
        }
        $upper = min($maxSeg, $len);
        $k = self::MIN_SEGMENTS + $this->pick('varpack-segcount-' . $idx, 0, max(0, $upper - self::MIN_SEGMENTS));
        $k = max(self::MIN_SEGMENTS, min($upper, $k));

        $cuts = $this->splitPoints($len, $k, $idx);
        $segs = [];
        $prev = 0;
        foreach ($cuts as $c) {
            $segs[] = substr($value, $prev, $c - $prev);
            $prev = $c;
        }
        $segs[] = substr($value, $prev);

        $parts = [];
        foreach ($segs as $si => $seg) {
            // 每段独立选引号风格：同一行里的拼接段看起来不像同一种"编码"
            $dbl = $this->pick('varpack-quote-' . $idx . '-' . $si, 0, 2) === 0;
            $parts[] = $this->quote($seg, $dbl);
        }
        // 廉价噪声：随机插入一个空串段（`'a'.''.'b'`）与一层多余的括号
        if ($this->pick('varpack-noise-' . $idx, 0, 3) === 0) {
            array_splice($parts, $this->pick('varpack-noisepos-' . $idx, 0, count($parts)), 0, ["''"]);
        }
        if ($this->pick('varpack-paren-' . $idx, 0, 4) === 0) {
            $parts[0] = '(' . $parts[0] . ')';
        }
        return implode('.', $parts);
    }

    /**
     * 生成 k-1 个递增切点，每段至少 1 字节。
     * 先均分再抖动，既避免"全部两字节"的机械感，也不会出现超长尾段。
     *
     * @return array<int,int>
     */
    private function splitPoints(int $len, int $k, int $idx): array
    {
        if ($k <= 1) {
            return [];
        }
        $cuts = [];
        $prev = 0;
        for ($j = 1; $j < $k; $j++) {
            $remainingSegs = $k - $j;                 // 本切点之后还要切几段
            $ideal = (int) round($len * $j / $k);
            $jitter = $this->pick('varpack-cut-' . $idx . '-' . $j, -1, 1);
            $pos = $ideal + $jitter;
            // 必须给后面留出 remainingSegs 个字节，且自己至少前进 1 字节
            $min = $prev + 1;
            $max = $len - $remainingSegs;
            if ($max < $min) {
                $max = $min;
            }
            $pos = max($min, min($max, $pos));
            $cuts[] = $pos;
            $prev = $pos;
        }
        return $cuts;
    }

    /** 把一段原始字节写成 PHP 字符串字面量（单/双引号两种形态） */
    private function quote(string $seg, bool $dbl): string
    {
        if (!$dbl) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $seg) . "'";
        }
        // 双引号串里 $ 会触发插值、\ 会触发转义、{ 可能触发复杂插值
        return '"' . str_replace(
            ['\\', '"', '$'],
            ['\\\\', '\\"', '\\$'],
            $seg
        ) . '"';
    }

    /**
     * 把表达式源码切成 token（去掉开标签），供替换单个字面量 token 使用。
     * 直接改 token 文本会让后续层把表达式当成"一个字符串字面量"，
     * 引号翻转 / 字符串编码会据此误判，故必须真正重词法化。
     *
     * @return array<int,mixed>
     */
    private function exprTokens(string $expr): array
    {
        $toks = Parser::tokenize('<?php ' . $expr);
        if ($toks !== [] && is_array($toks[0]) && $toks[0][0] === T_OPEN_TAG) {
            array_shift($toks);
        }
        return $toks;
    }

    // ============================================================
    //  作用域 / 语句分析
    // ============================================================

    /**
     * 标出所有 function / class / interface / trait / enum 体（含参数表）的
     * 起止区间，区间内不做任何改写。
     *
     * 说明：闭包 `function () use ($x) { … }` 与匿名类 `new class { … }` 同样覆盖；
     * 箭头函数 `fn() => …` 没有块体，其表达式内的拆分是安全的（仍是常量拼接），
     * 故不单独标记。
     *
     * @param array<int,mixed> $tokens
     * @return array<int,array{0:int,1:int}>
     */
    private function bodyRanges(array $tokens): array
    {
        $ranges = [];
        $n = count($tokens);
        $T_ENUM = defined('T_ENUM') ? T_ENUM : -1;
        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            $type = $tok[0];
            // 箭头函数 `fn() => expr`：没有块体，但它的表达式同样属于"函数内部"，
            // 不是"最外层变量内容"。按"到同层 , / ; / ) 结束"划出区间一并跳过。
            if (defined('T_FN') && $type === T_FN) {
                $end = $this->arrowBodyEnd($tokens, $i);
                if ($end !== null) {
                    $ranges[] = [$i, $end];
                    $i = $end;
                }
                continue;
            }
            $isDecl = $type === T_FUNCTION || $type === T_CLASS || $type === T_INTERFACE
                || $type === T_TRAIT || $type === $T_ENUM;
            if (!$isDecl) {
                continue;
            }
            $prev = $this->prevSignificant($tokens, $i);
            // use function foo; 不是声明
            if ($type === T_FUNCTION && $prev !== null && is_array($tokens[$prev]) && $tokens[$prev][0] === T_USE) {
                continue;
            }
            // Foo::class 里的 class 不是声明
            if ($type === T_CLASS && $prev !== null && is_array($tokens[$prev]) && $tokens[$prev][0] === T_DOUBLE_COLON) {
                continue;
            }
            $open = $this->bodyOpenBrace($tokens, $i);
            if ($open === null) {
                continue; // 抽象方法 / 接口方法：无块体
            }
            $close = $this->matchBrace($tokens, $open);
            if ($close === null) {
                continue;
            }
            $ranges[] = [$i, $close];
            // 跳到块尾之外继续扫（嵌套声明已在区间内，无需重复标记）
            $i = $close;
        }
        return $ranges;
    }

    /**
     * 箭头函数体的结束下标：从 T_FN 起到 `=>` 后的表达式末尾。
     * 结束条件：同层（相对 `=>` 的括号深度为 0）的 `,` / `;` / 外层 `)` / `]` / `}`。
     * 解析不出来时返回 null（宁可不标记，也不误标整段代码）。
     *
     * @param array<int,mixed> $tokens
     */
    private function arrowBodyEnd(array $tokens, int $from): ?int
    {
        $n = count($tokens);
        $paren = 0;
        $arrowAt = null;
        for ($i = $from + 1; $i < $n; $i++) {
            $tok = $tokens[$i];
            $txt = is_array($tok) ? $tok[1] : $tok;
            if ($txt === '(' || $txt === '[') {
                $paren++;
                continue;
            }
            if ($txt === ')' || $txt === ']') {
                if ($paren > 0) {
                    $paren--;
                }
                continue;
            }
            if ($paren === 0 && is_array($tok) && $tok[0] === T_DOUBLE_ARROW) {
                $arrowAt = $i;
                break;
            }
            if ($paren === 0 && ($txt === ';' || $txt === '{')) {
                return null;
            }
        }
        if ($arrowAt === null) {
            return null;
        }
        $depth = 0;
        for ($i = $arrowAt + 1; $i < $n; $i++) {
            $tok = $tokens[$i];
            $txt = is_array($tok) ? $tok[1] : $tok;
            if ($txt === '(' || $txt === '[' || $txt === '{') {
                $depth++;
                continue;
            }
            if ($txt === ')' || $txt === ']' || $txt === '}') {
                if ($depth === 0) {
                    return max($arrowAt, $i - 1);
                }
                $depth--;
                continue;
            }
            if ($depth === 0 && ($txt === ',' || $txt === ';')) {
                return max($arrowAt, $i - 1);
            }
        }
        return $n - 1;
    }

    /**
     * 声明 token 之后第一个属于"体"的 `{`。
     * 跳过参数表 / 返回类型 / 闭包 use 列表；遇到 `;` 说明没有体。
     *
     * @param array<int,mixed> $tokens
     */
    private function bodyOpenBrace(array $tokens, int $from): ?int
    {
        $n = count($tokens);
        $paren = 0;
        for ($i = $from + 1; $i < $n; $i++) {
            $txt = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if ($txt === '(' || $txt === '[') {
                $paren++;
                continue;
            }
            if ($txt === ')' || $txt === ']') {
                if ($paren > 0) {
                    $paren--;
                }
                continue;
            }
            if ($txt === ';' && $paren === 0) {
                return null;
            }
            if ($txt === '{' && $paren === 0) {
                return $i;
            }
        }
        return null;
    }

    /** 从 `{` 找到配对的 `}`（含嵌套） */
    private function matchBrace(array $tokens, int $open): ?int
    {
        $depth = 0;
        $n = count($tokens);
        for ($i = $open; $i < $n; $i++) {
            $txt = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if ($txt === '{') {
                $depth++;
            } elseif ($txt === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * 每条语句的"赋值号位置"表：stmtId => token 下标。
     * 语句按顶层 `;` / `{` / `}` / PHP 开闭标签切分，`for (…)` 内的分号不计入。
     *
     * @param array<int,mixed> $tokens
     * @return array<int,int>
     */
    private function assignStatements(array $tokens): array
    {
        $out = [];
        $stmt = 0;
        $paren = 0;
        foreach ($tokens as $i => $tok) {
            $txt = is_array($tok) ? $tok[1] : $tok;
            $type = is_array($tok) ? $tok[0] : null;
            if ($txt === '(' || $txt === '[') {
                $paren++;
                continue;
            }
            if ($txt === ')' || $txt === ']') {
                if ($paren > 0) {
                    $paren--;
                }
                continue;
            }
            if ($paren === 0 && ($txt === ';' || $txt === '{' || $txt === '}'
                || $type === T_OPEN_TAG || $type === T_CLOSE_TAG || $type === T_OPEN_TAG_WITH_ECHO)) {
                $stmt++;
                continue;
            }
            if (!isset($out[$stmt]) && ($txt === '=' || $type === T_CONCAT_EQUAL)) {
                $out[$stmt] = (int) $i;
            }
        }
        return $out;
    }

    /**
     * token 属于哪条语句（与 assignStatements 同一套切分规则）。
     * 逐次调用是 O(n)，但候选字面量数量有限，且省去维护映射数组的内存。
     *
     * @param array<int,mixed> $tokens
     */
    private function stmtIdOf(array $tokens, int $index): int
    {
        $stmt = 0;
        $paren = 0;
        for ($i = 0; $i <= $index; $i++) {
            $tok = $tokens[$i] ?? '';
            $txt = is_array($tok) ? $tok[1] : $tok;
            $type = is_array($tok) ? $tok[0] : null;
            if ($i === $index) {
                return $stmt;
            }
            if ($txt === '(' || $txt === '[') {
                $paren++;
                continue;
            }
            if ($txt === ')' || $txt === ']') {
                if ($paren > 0) {
                    $paren--;
                }
                continue;
            }
            if ($paren === 0 && ($txt === ';' || $txt === '{' || $txt === '}'
                || $type === T_OPEN_TAG || $type === T_CLOSE_TAG || $type === T_OPEN_TAG_WITH_ECHO)) {
                $stmt++;
            }
        }
        return -1;
    }

    /** 字符串之后（跳过空白/注释）是否紧跟 `=>` */
    private function nextSignificantIsArrow(array $tokens, int $index): bool
    {
        $n = count($tokens);
        for ($i = $index + 1; $i < $n; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return is_array($tok) && $tok[0] === T_DOUBLE_ARROW;
        }
        return false;
    }

    /** @param array<int,mixed> $tokens */
    private function prevSignificant(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /** @param array<int,array{0:int,1:int}> $ranges */
    private function inRanges(int $index, array $ranges): bool
    {
        foreach ($ranges as $r) {
            if ($index >= $r[0] && $index <= $r[1]) {
                return true;
            }
        }
        return false;
    }

    // ============================================================
    //  字面量解码 / 确定性随机
    // ============================================================

    /**
     * 简单字面量 → 真实字节串（无插值）。无法安全解码返回 null。
     * 与 StringEncoder::decodeLiteral 同规则，但独立实现：本层只依赖
     * "拆开再接回去必须逐字节相等"，不需要 HTML / 多方案逻辑。
     */
    private function decodeLiteral(string $text): ?string
    {
        if (strlen($text) < 2) {
            return null;
        }
        $q = $text[0];
        if (($q !== '"' && $q !== "'") || $text[strlen($text) - 1] !== $q) {
            return null;
        }
        $inner = substr($text, 1, -1);
        if ($q === "'") {
            // 单引号只有 \\ 与 \' 是转义；其余反斜杠原样保留
            return preg_replace('/\\\\([\\\\\'])/', '$1', $inner) ?? null;
        }
        return $this->decodeDoubleQuoted($inner);
    }

    private function decodeDoubleQuoted(string $inner): ?string
    {
        $out = '';
        $len = strlen($inner);
        $i = 0;
        while ($i < $len) {
            $c = $inner[$i];
            if ($c !== '\\' || $i + 1 >= $len) {
                $out .= $c;
                $i++;
                continue;
            }
            $n = $inner[$i + 1];
            switch ($n) {
                case '\\': $out .= '\\'; $i += 2; break;
                case '"':  $out .= '"';  $i += 2; break;
                case '$':  $out .= '$';  $i += 2; break;
                case 'n':  $out .= "\n"; $i += 2; break;
                case 'r':  $out .= "\r"; $i += 2; break;
                case 't':  $out .= "\t"; $i += 2; break;
                case 'v':  $out .= "\v"; $i += 2; break;
                case 'e':  $out .= "\e"; $i += 2; break;
                case 'f':  $out .= "\f"; $i += 2; break;
                case 'x':
                    if (preg_match('/^[0-9a-fA-F]{1,2}/', substr($inner, $i + 2), $m)) {
                        $out .= chr((int) hexdec($m[0]));
                        $i += 2 + strlen($m[0]);
                    } else {
                        $out .= '\\x';
                        $i += 2;
                    }
                    break;
                case 'u':
                    if (preg_match('/^\{([0-9a-fA-F]+)\}/', substr($inner, $i + 2), $m)) {
                        $out .= Utf8::chr((int) hexdec($m[1]));
                        $i += 2 + strlen($m[0]);
                    } else {
                        $out .= '\\u';
                        $i += 2;
                    }
                    break;
                default:
                    if (preg_match('/^[0-7]{1,3}/', substr($inner, $i + 1), $m)) {
                        $out .= chr((int) octdec($m[0]));
                        $i += 1 + strlen($m[0]);
                    } else {
                        $out .= '\\' . $n;
                        $i += 2;
                    }
            }
        }
        return $out;
    }

    /** salt 非空时确定性选择，为空时真随机 */
    private function pick(string $label, int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }
        return $this->salt->isEmpty()
            ? random_int($min, $max)
            : $this->salt->deriveInt($label, $min, $max);
    }
}
