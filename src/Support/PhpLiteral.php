<?php
/**
 * PHP 字符串字面量解码（严格对齐 PHP 语义）
 *
 * 为什么单独抽一个类：`stripcslashes()` 看起来是"标准 C 风格反转义"，但它和 PHP
 * 双引号字符串的真实语义有 5 类差异（实测 PHP 8.3）：
 *
 *   | 转义 | PHP 双引号真实值      | stripcslashes()      |
 *   |------|----------------------|----------------------|
 *   | \d \w \s \/ \z \q …（未知） | 反斜杠 + 字符（原样） | 只剩字符（丢反斜杠）|
 *   | \a   | 反斜杠 + 'a'（PHP 不认） | 0x07（响铃）      |
 *   | \b   | 反斜杠 + 'b'（PHP 不认） | 0x08（退格）      |
 *   | \e   | 0x1B（ESC）           | 字符 'e'             |
 *   | \u{XXXX} | UTF-8 码点        | `u{XXXX}`（不解）    |
 *
 * 这直接导致混淆器把**正则模式串**（`"/\d+/"` → `"/d+/"`，语义从"任意数字"变成
 * "字母 d"）、**Windows 路径**（`"C:\Windows"` → `"C:Windows"`）、带 `\e` 的终端
 * 转义序列全部改错，而且产物 `php -l` 干净、运行不报错——静默算错，最难发现的一类。
 *
 * 本类严格实现 PHP 双引号 / 单引号语义：
 *   - 双引号：`\n \r \t \v \e \f \\ \$ \"`；八进制 `\0`~`\777`；十六进制 `\xH`~`\xHH`；
 *     Unicode `\u{...}`；其余 `\X` 原样保留反斜杠。
 *   - 单引号：仅 `\\` 与 `\'` 是转义，其余反斜杠原样。
 *   - 含 `$`（插值）/ `{`（复杂插值）的双引号串无法静态求值 → 返回 null。
 */
declare(strict_types=1);

require_once __DIR__ . '/Utf8.php';

final class PhpLiteral
{
    /**
     * 解码一个「带引号」的字面量文本（含首尾引号）为真实字符串值。
     * 无法安全静态求值（含插值、非法形态）时返回 null。
     */
    public static function decode(string $raw): ?string
    {
        $len = strlen($raw);
        if ($len < 2) {
            return null;
        }
        $q = $raw[0];
        if ($q !== '"' && $q !== "'") {
            return null;
        }
        if ($raw[$len - 1] !== $q) {
            return null;
        }
        return $q === "'"
            ? self::decodeSingle(substr($raw, 1, -1))
            : self::decodeDouble(substr($raw, 1, -1));
    }

    /** 单引号内部文本：仅 `\\` 与 `\'` 是转义，其余反斜杠原样保留。 */
    public static function decodeSingle(string $inner): string
    {
        $out = '';
        $len = strlen($inner);
        $i = 0;
        while ($i < $len) {
            $c = $inner[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $n = $inner[$i + 1];
                if ($n === '\\' || $n === "'") {
                    $out .= $n;
                    $i += 2;
                    continue;
                }
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /**
     * 双引号内部文本 → 真实值。
     * 含未转义的 `$` 或 `{`（插值）时返回 null——那不是纯字面量，静态求值不可靠。
     */
    public static function decodeDouble(string $inner): ?string
    {
        $out = '';
        $len = strlen($inner);
        $i = 0;
        while ($i < $len) {
            $c = $inner[$i];
            // 插值触发条件（PHP 实测）：`$` 后跟标识符起始字符 `[A-Za-z_]` 或 `{`；
            // `{` 后跟 `$`。其余情况 `$` / `{` 都是普通字面字符——正则里的 `{3}`、
            // 结尾锚点 `$/`、`$1` 都很常见，误判会让整类模式串无法预处理。
            if ($c === '$' && preg_match('/[A-Za-z_{]/', $inner[$i + 1] ?? '')) {
                return null;
            }
            if ($c === '{' && ($inner[$i + 1] ?? '') === '$') {
                return null;
            }
            if ($c !== '\\' || $i + 1 >= $len) {
                $out .= $c;
                $i++;
                continue;
            }
            $n = $inner[$i + 1];
            switch ($n) {
                case 'n':  $out .= "\n"; $i += 2; break;
                case 'r':  $out .= "\r"; $i += 2; break;
                case 't':  $out .= "\t"; $i += 2; break;
                case 'v':  $out .= "\v"; $i += 2; break;
                case 'e':  $out .= "\e"; $i += 2; break;
                case 'f':  $out .= "\f"; $i += 2; break;
                case '\\': $out .= '\\'; $i += 2; break;
                case '$':  $out .= '$';  $i += 2; break;
                case '"':  $out .= '"';  $i += 2; break;
                case 'x':
                    // \x 后跟 1~2 位十六进制；0 位时 PHP 保留字面 `\x`
                    if (preg_match('/^[0-9a-fA-F]{1,2}/', substr($inner, $i + 2), $m)) {
                        $out .= chr((int) hexdec($m[0]));
                        $i += 2 + strlen($m[0]);
                    } else {
                        $out .= '\\x';
                        $i += 2;
                    }
                    break;
                case 'u':
                    // \u{...}：码点。PHP 8 起支持；无法解析时保留字面 `\u`
                    if (preg_match('/^\{([0-9a-fA-F]+)\}/', substr($inner, $i + 2), $m)) {
                        $out .= Utf8::chr((int) hexdec($m[1]));
                        $i += 2 + strlen($m[0]);
                    } else {
                        $out .= '\\u';
                        $i += 2;
                    }
                    break;
                default:
                    // 八进制：\0 ~ \777（1~3 位八进制数字）
                    if (preg_match('/^[0-7]{1,3}/', substr($inner, $i + 1), $m)) {
                        $out .= chr((int) octdec($m[0]));
                        $i += 1 + strlen($m[0]);
                    } else {
                        // 未知转义：PHP 原样保留反斜杠与字符（不与 stripcslashes 同）
                        $out .= '\\' . $n;
                        $i += 2;
                    }
            }
        }
        return $out;
    }
}
