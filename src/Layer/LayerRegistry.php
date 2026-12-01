<?php
/**
 * 分层路由表（LayerRegistry）
 *
 * 把分层 JSON / 等级预设里的 layer.name 映射到"层类型"。Obfuscator::applyLayer()
 * 据此决定：token 级层作用于 token 流，shell:* 层包裹源码字符串，inject 为注入层。
 *
 * 这是唯一权威的"已知层名"清单 —— Config::fromLayeredJson() 也会用 names() 做校验。
 */

declare(strict_types=1);

final class LayerRegistry
{
    /** token 级层：作用于同一 token 流，按序累积 */
    private const TOKEN = [
        'var', 'func', 'class', 'controlflow', 'statemachine', 'number',
        'string', 'comment', 'stat', 'ws', 'dead', 'junk_runtime', 'token', 'semantic',
        'anti_ast', 'logic',
        // v1.2.5：编译时优化（常量折叠）与函数型代码打散
        'constfold', 'funcsplit', 'decoy',
        // v1.3.0：运行时环境门闩（PHP 版本 / 时间 / 反调试布尔 / 是否被 include）
        'envgate',
        // v1.3.2：最外层变量内容编码（顶层赋值的字面量拆成常量拼接）
        'varpack',
    ];

    /** 源码头/尾包裹层（shell）：按序包裹源码字符串；数组越靠后 = 越外层 */
    private const SHELL = [
        'shell:anti_debug', 'shell:anti_hook',   // 最内层：被后续编码壳裹入密文藏匿
        'shell:module_link',                      // 最内层：原生模块链接（非 VM 档位亦可用），内联定义与改写调用点一并被外套加密
        'shell:vm', 'shell:eval', 'shell:gz', 'shell:anti_strip',
        'shell:honeypot',                         // 次外层：钓鱼区，须在毒化壳之前注入（落在受护区内）
        'shell:newline_poison',                   // 次外层：换行缠绕，须在毒化壳之前注入（换行随内层一同加密进密文）
        'shell:structpoison',                     // 次外层：受护区指纹进密钥派生（篡改即解出乱码）
        'shell:anti_tamper', 'shell:license',     // 最外层：明文锚点须可见（毒化壳在内侧，互不破坏）
    ];

    /** 特殊层：仅做注入，不改变主流程逻辑 */
    private const SPECIAL = ['inject'];

    /** @return array<string,array{kind:string}> */
    public static function names(): array
    {
        $m = [];
        foreach (self::TOKEN as $n) {
            $m[$n] = ['kind' => 'token'];
        }
        foreach (self::SHELL as $n) {
            $m[$n] = ['kind' => 'shell'];
        }
        foreach (self::SPECIAL as $n) {
            $m[$n] = ['kind' => 'inject'];
        }
        return $m;
    }

    /** @return 'token'|'shell'|'inject'|null */
    public static function kind(string $name): ?string
    {
        return self::names()[$name]['kind'] ?? null;
    }

    public static function isToken(string $name): bool
    {
        return self::kind($name) === 'token';
    }

    public static function isShell(string $name): bool
    {
        return self::kind($name) === 'shell';
    }

    /** shell:vm 内部标记，便于 Obfuscator 选择驱动 */
    public static function shellKey(string $name): string
    {
        return substr($name, strlen('shell:'));
    }
}
