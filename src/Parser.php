<?php
/**
 * PHP 源码解析封装
 *
 * 基于 token_get_all 的源码解析，保留 token 位置与结构，并提供"相邻有效 token"
 * 的辅助查询，供各混淆模块做上下文判断（避免脆弱的字符串替换）。
 */

declare(strict_types=1);

final class Parser
{
    /**
     * 将源码切分为 token 数组。
     * 每个元素：单字符符号为 string；词法符号为 [type, text, line]。
     * @return array<int, mixed>
     */
    public static function tokenize(string $code): array
    {
        $tokens = @token_get_all($code);
        // token_get_all 对未闭合的 heredoc 等会返回 false，做兜底
        if (!is_array($tokens)) {
            throw new RuntimeException('源码无法被 tokenizer 解析（可能存在语法错误）');
        }
        // 入口处统一把 `${name}` 归一为 `{$name}`：所有下游层（变量改名、字符串编码、
        // 结构分析）都按 T_VARIABLE 识别变量，`${name}` 里的名字是 T_STRING_VARNAME，
        // 不归一就会被当成"不存在的变量名"而漏改，产物直接 Undefined variable。
        return self::normalizeDollarBraces($tokens);
    }

    /** 是否为数组型 token（即带类型的词法符号） */
    public static function isToken($tok): bool
    {
        return is_array($tok);
    }

    /** 取 token 类型（单字符返回其 ASCII 值，数组返回 token 类型常量） */
    public static function type($tok)
    {
        return is_array($tok) ? $tok[0] : $tok;
    }

    /** 取 token 文本 */
    public static function text($tok): string
    {
        return is_array($tok) ? $tok[1] : $tok;
    }

    /**
     * 类型分隔符判定：'|'（联合类型）/ '&'（交集类型）。
     *
     * 注意 PHP 8.1+ 词法变更：非引用位置的 &（如 `A&B $x`、`): A&B {`）
     * 不再是裸字符 '&'，而是数组型 token
     * T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG；仅当 & 后紧跟变量或
     * `...`（引用传参 `&$x`）时才保留另一种 AMPERSAND token。
     * 调用方需确保已处于类型上下文（参数列表/返回类型/catch 子句）后使用。
     */
    public static function isTypeSeparator($tok): bool
    {
        if (is_string($tok)) {
            return $tok === '|' || $tok === '&';
        }
        if (!is_array($tok)) {
            return false;
        }
        return defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG')
            && $tok[0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
    }

    /**
     * 从 $i 向【前】找到第 $step 个"非空白非注释"的 token 索引。
     * 找不到返回 -1。
     */
    public static function prevSignificant(array $tokens, int $i, int $step = 1): int
    {
        $count = 0;
        for ($j = $i - 1; $j >= 0; $j--) {
            if (self::isWhitespaceOrComment($tokens[$j])) {
                continue;
            }
            if (++$count === $step) {
                return $j;
            }
        }
        return -1;
    }

    /**
     * 从 $i 向【后】找到第 $step 个"非空白非注释"的 token 索引。
     */
    public static function nextSignificant(array $tokens, int $i, int $step = 1): int
    {
        $count = 0;
        $n = count($tokens);
        for ($j = $i + 1; $j < $n; $j++) {
            if (self::isWhitespaceOrComment($tokens[$j])) {
                continue;
            }
            if (++$count === $step) {
                return $j;
            }
        }
        return -1;
    }

    public static function isWhitespaceOrComment($tok): bool
    {
        if (!is_array($tok)) {
            return false;
        }
        return in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true);
    }

    /** 判断 token 是否处于 heredoc / nowdoc 区域内（用于跳过危险重命名） */
    public static function isInsideHeredoc(array $tokens, int $i): bool
    {
        $depth = 0;
        for ($j = 0; $j <= $i; $j++) {
            $t = $tokens[$j];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_START_HEREDOC) {
                $depth++;
            } elseif ($t[0] === T_END_HEREDOC) {
                $depth--;
            }
        }
        return $depth > 0;
    }

    /**
     * 把字符串插值里的 `${name}` / `${name[...]}` 归一为等价的 `{$name}` / `{$name[...]}`。
     *
     * 为什么必须归一：`${a}` 在 token 流里是
     *   T_DOLLAR_OPEN_CURLY_BRACES('${')  T_STRING('a')  '}'
     * —— 变量名只是普通 T_STRING，不是 T_VARIABLE。变量重命名层按 T_VARIABLE 收集
     * 名字、按映射改写，于是 `$a` 被改名而 `${a}` 里的 `a` 没被改，两者脱钩：
     * 产物报 "Undefined variable $a"、`"${a}x"` 静默变成 `"x"`。
     *
     * 归一后就是标准的 `{$a}` 形态（T_CURLY_OPEN + T_VARIABLE + '}'），所有下游层
     * 天然按普通变量处理；顺带把 PHP 8.2 起废弃、PHP 9 将移除的语法提前消化掉。
     *
     * 只改写「`${` 紧跟单个标识符，且其后是 `}` 或 `[`」这一无歧义形态；
     * `${expr}`（变量变量，如 `${'a'.'b'}`、`${foo()}`）原样保留。
     *
     * @param array<int,mixed> $tokens
     * @return array<int,mixed>
     */
    public static function normalizeDollarBraces(array $tokens): array
    {
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_DOLLAR_OPEN_CURLY_BRACES) {
                continue;
            }
            // 必须紧邻：`${ a }` 不是合法插值，改写成 `{ $a }` 会直接语法错误
            // `${name}` 里的名字是 T_STRING_VARNAME（PHP 7+ 的专用 token），不是 T_STRING
            if ($i + 1 >= $n || !is_array($tokens[$i + 1])
                || !in_array($tokens[$i + 1][0], [T_STRING_VARNAME, T_STRING], true)) {
                continue;
            }
            $k = self::nextSignificant($tokens, $i + 1);
            if ($k < 0) {
                continue;
            }
            $kt = $tokens[$k];
            if (!(is_string($kt) && ($kt === '}' || $kt === '['))) {
                continue; // `${expr}` 变量变量：不属于本归一范围
            }
            $name = (string) $tokens[$i + 1][1];
            $line = $t[2] ?? 0;
            $tokens[$i] = [T_CURLY_OPEN, '{', $line];
            $tokens[$i + 1] = [T_VARIABLE, '$' . $name, $tokens[$i + 1][2] ?? $line];
        }
        return $tokens;
    }
}
