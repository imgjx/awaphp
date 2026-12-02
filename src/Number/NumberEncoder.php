<?php
/**
 * 数字编码（NumberEncoder）
 *
 * 将数字常量改写为等价的"看起来不一样"的表达式：
 *  - 非负整数：0x 十六进制 / (N+0) / (N-0) / (N*1) / ((N)) 随机选取
 *  - 负数（由单独的 '-' + 正数构成）：对正数部分编码，符号保留
 *  - 浮点：((N)) / (N*1.0) 等形式
 *
 * 数字表达式依旧是常量表达式，故在常量上下文中也安全（如数组键、for 初值、下标）。
 */

declare(strict_types=1);

final class NumberEncoder
{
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
        if (!$config->get('num_enc')) {
            return $tokens;
        }
        $rand = new Random($this->salt->getSalt() . ':num');
        $n = count($tokens);
        // declare(...) 的实参必须是【字面量】：`declare(strict_types=1)` 里的 1 被改写成
        // `(0x1)` 后，php -l 依然通过（常量表达式），但运行期直接致命：
        // "declare(strict_types) value must be a literal"。故整条 declare(...) 跳过。
        $skip = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_DECLARE) {
                continue;
            }
            $d = 0;
            for ($k = $i + 1; $k < $n; $k++) {
                $tx = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                if ($tx === '(') {
                    $d++;
                } elseif ($tx === ')') {
                    $d--;
                    if ($d === 0) {
                        break;
                    }
                }
                $skip[$k] = true;
            }
        }

        // break/continue 的层数操作数必须是【裸整数字面量】：PHP 的语法是
        // `continue T_LNUMBER`，不接受任何表达式。改写成 `(0x2)` 后 php -l 直接
        // 报 "'continue' operator with non-integer operand is no longer supported"。
        // WordPress 整站实测命中 22 个文件（switch 里的 `break 2;` / `continue 2;`）。
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || ($t[0] !== T_BREAK && $t[0] !== T_CONTINUE)) {
                continue;
            }
            $j = Parser::nextSignificant($tokens, $i + 1);
            if ($j > $i && $j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_LNUMBER) {
                $skip[$j] = true;
            }
        }

        for ($i = 0; $i < $n; $i++) {
            if (isset($skip[$i])) {
                continue;
            }
            $tok = $tokens[$i];
            if (!is_array($tok)) {
                continue;
            }
            if ($tok[0] === T_LNUMBER) {
                $v = $this->parseInt($tok[1]);
                if ($v === null) {
                    continue; // 超出 int 范围 / 无法安全求值：原样保留，宁可不混淆也不能改值
                }
                $tokens[$i][1] = $this->encodeInt($v, $rand);
            } elseif ($tok[0] === T_DNUMBER) {
                $v = $this->parseFloat($tok[1]);
                if ($v === null) {
                    continue;
                }
                $tokens[$i][1] = $this->encodeFloat($v, $rand);
            }
        }
        $this->logger->debug('数字编码：数字常量已改写');
        return $tokens;
    }

    private function encodeInt(int $v, Random $rand): string
    {
        // 注意：单独的 '-' 由上游 token 处理，这里只编码非负幅度
        $abs = (string) abs($v);
        if (!ctype_digit($abs) || (int) $abs > PHP_INT_MAX) {
            return '(' . $v . ')';
        }
        $n = (int) $abs;
        $forms = [
            '(0x' . dechex($n) . ')',
            '(0X' . strtoupper(dechex($n)) . ')',
            '(0b' . decbin($n) . ')',
            '(0' . decoct($n) . ')',
            '(' . $abs . '+0)',
            '(' . $abs . '-0)',
            '(' . $abs . '*1)',
            '((' . $abs . '))',
            '(' . $abs . '^0)',
            '(' . $abs . '|0)',
            '(' . $abs . '&' . $abs . ')',
        ];
        $chosen = $forms[$rand->int(count($forms))];
        return $v < 0 ? '-' . $chosen : $chosen;
    }

    private function encodeFloat(float $v, Random $rand): string
    {
        $repr = var_export($v, true);
        $forms = [
            '((' . $repr . '))',
            '(' . $repr . '*1.0)',
            '(' . $repr . '+0.0)',
            '(' . $repr . '-0.0)',
            '(1.0*' . $repr . ')',
            '(' . $repr . '/1.0)',
        ];
        return $forms[$rand->int(count($forms))];
    }

    /**
     * 正确解析整数字面量。支持：
     *   十进制 / 数字分隔符（1_000_000，PHP 7.4+）/ 0x 十六进制 /
     *   0b 二进制 / 0o 八进制（PHP 8.1+）/ 0 前缀八进制（017）。
     *
     * 早先的实现直接 `(int) $text`，对三类合法字面量会**静默改值**：
     *   `0o777`      → (int)"0o777"  = 0     （原生 511）
     *   `1_000_000`  → (int)"1_000_0… = 1     （原生 1000000）
     *   `017`        → (int)"017"    = 17    （原生 15）
     * 越界字面量（`9223372036854775808`、`0xFFFFFFFFFFFFFFFF`）在 PHP 里是 float，
     * 强转 int 会饱和成 PHP_INT_MAX —— 同样必须放弃编码而不是猜。
     *
     * @return int|null null = 无法精确求值，调用方应原样保留 token
     */
    private function parseInt(string $text): ?int
    {
        $t = str_replace('_', '', trim($text));
        if ($t === '') {
            return null;
        }
        if (preg_match('/^0[xX]([0-9a-fA-F]+)$/', $t, $m)) {
            $v = hexdec($m[1]);
            return is_int($v) ? $v : null; // 超出 int 位宽时 hexdec 返回 float
        }
        if (preg_match('/^0[bB]([01]+)$/', $t, $m)) {
            $v = bindec($m[1]);
            return is_int($v) ? $v : null;
        }
        if (preg_match('/^0[oO]([0-7]+)$/', $t, $m)) {
            $v = octdec($m[1]);
            return is_int($v) ? $v : null;
        }
        if (preg_match('/^0[0-7]+$/', $t)) {
            $v = octdec($t);
            return is_int($v) ? $v : null;
        }
        if (!preg_match('/^(0|[1-9][0-9]*)$/', $t)) {
            return null;
        }
        $v = (int) $t;
        // 十进制越界：(int) 会饱和，用字符串回写比对来识别
        return (string) $v === $t ? $v : null;
    }

    /**
     * 解析浮点字面量（去除数字分隔符后交给 PHP 自己的 strtod，与原生同精度）。
     * 非有限值（`1e400` → INF）放弃编码：`INF` 参与乘加会污染常量折叠。
     */
    private function parseFloat(string $text): ?float
    {
        $v = (float) str_replace('_', '', trim($text));
        return is_finite($v) ? $v : null;
    }
}
