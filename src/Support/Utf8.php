<?php
/**
 * UTF-8 最小工具（不依赖 mbstring）
 *
 * 构建期有多处需要「按码点取字符 / 由码点生成字符」：VM 生成器的 CJK 标识符、
 * 字符串层对 `"\u{XXXX}"` 字面量的解码、include 解析器还原 Unicode 文件名。
 * 这些位置原先直接调用 `mb_chr()` / `mb_substr()`，但 mbstring 属于**可选扩展**：
 * 精简版 PHP（Alpine 官方镜像、`--disable-mbstring` 自编译、部分面板发行版）
 * 根本没有它，于是构建期直接
 *
 *   PHP Fatal error: Uncaught Error: Call to undefined function mb_chr()
 *
 * 整个 VM 档位无法构建——这不是"降级"，是硬崩。本类用纯位运算实现所需最小能力，
 * 让混淆器在只有 tokenizer/zlib 的环境里也能跑完全流程。
 *
 * 仅覆盖项目实际需要的两件事：码点 → UTF-8 字节串、按码点下标取单字符。
 */

declare(strict_types=1);

final class Utf8
{
    /** 合法 Unicode 标量上限 */
    private const MAX_CP = 0x10FFFF;

    /**
     * 码点 → UTF-8 字节串（等价 mb_chr($cp, 'UTF-8')）。
     *
     * 非法码点（负数、超出 U+10FFFF、UTF-16 代理区）返回 '?':
     * 宁可生成一个可读字符，也不让构建期抛错或产出非法 UTF-8 标识符
     * （后者会让 php -l 报 "unexpected variable" 并触发整层回滚）。
     */
    public static function chr(int $cp): string
    {
        if ($cp < 0 || $cp > self::MAX_CP || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
            return '?';
        }
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6))
                . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12))
                . chr(0x80 | (($cp >> 6) & 0x3F))
                . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18))
            . chr(0x80 | (($cp >> 12) & 0x3F))
            . chr(0x80 | (($cp >> 6) & 0x3F))
            . chr(0x80 | ($cp & 0x3F));
    }

    /**
     * 按【码点】取第 $i 个字符（等价 mb_substr($s, $i, 1, 'UTF-8')）。
     *
     * 越界返回 ''。遇到非法字节序列时按单字节步进，保证不进入死循环——
     * 输入是构建期自己的字符串常量，正常不会走到该分支。
     */
    public static function charAt(string $s, int $i): string
    {
        if ($i < 0 || $s === '') {
            return '';
        }
        $len = strlen($s);
        $pos = 0;
        $idx = 0;
        while ($pos < $len) {
            $b = ord($s[$pos]);
            if ($b < 0x80) {
                $n = 1;
            } elseif ($b < 0xC0) {
                $n = 1;              // 孤儿续字节：按单字节吞掉
            } elseif ($b < 0xE0) {
                $n = 2;
            } elseif ($b < 0xF0) {
                $n = 3;
            } else {
                $n = 4;
            }
            if ($idx === $i) {
                return substr($s, $pos, $n);
            }
            $pos += $n;
            $idx++;
        }
        return '';
    }

    /** 码点 → 单个字符，非法/空回退 $fallback（用于标识符生成） */
    public static function chrOr(int $cp, string $fallback): string
    {
        $c = self::chr($cp);
        return ($c === '' || $c === '?') ? $fallback : $c;
    }
}
