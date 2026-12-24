<?php
/**
 * 拟真命名器（NameStyle）
 *
 * 早期版本的守卫/诱饵命名带明显指纹（$__awa_p、__junk_xxx、__awa_anti_dbg_xxx、$__KEY、$__CODE），
 * 逆向者一眼即可识别"这是保护壳"并写出批量识别脚本。
 *
 * 本模块从常见业务词汇池中按 (salt, 用途标签) 确定性挑选组合，生成"看起来像业务代码"的名字：
 *   变量名：$cache_handler / $reqState / $userbuffer ...
 *   函数名：validate_handler / getCacheStore / build_query_table ...
 *   标记名：$log_chk_state（强制 snake_case 含下划线）
 *
 * 关键约束：
 *   - markerName() 生成的名字必然含 "_"。base64 字母表不含下划线，因此该串绝不会
 *     出现在任何 base64 密文中，可安全用作"整行自剔除"标记（见 AntiTamper）。
 *   - 同一 salt + 同一标签 => 同一名字，可复现；不同标签互不相同。
 */

declare(strict_types=1);

final class NameStyle
{
    private const HEADS = [
        'data', 'user', 'req', 'resp', 'cache', 'store', 'sess', 'auth', 'token', 'ctx',
        'cfg', 'conf', 'env', 'buf', 'seg', 'meta', 'entry', 'rec', 'item', 'node',
        'conn', 'client', 'server', 'host', 'path', 'file', 'str', 'num', 'arr', 'map',
        'list', 'tree', 'heap', 'queue', 'stack', 'pool', 'tmp', 'cur', 'prev', 'next',
        'last', 'first', 'min', 'max', 'tot', 'cnt', 'sum', 'idx', 'pos', 'off',
        'len', 'size', 'flag', 'stat', 'log', 'msg', 'err', 'out', 'src', 'dst',
        'ref', 'val', 'key', 'id', 'name', 'type', 'kind', 'mode', 'lvl', 'depth',
        'col', 'row', 'cell', 'page', 'view', 'form', 'field', 'input', 'output', 'render',
        'build', 'proc', 'task', 'job', 'work', 'exec', 'run', 'call', 'send', 'recv',
        'load', 'save', 'read', 'write', 'open', 'close', 'init', 'reset', 'clear', 'flush',
        'push', 'pop', 'merge', 'split', 'join', 'walk', 'find', 'match', 'check', 'test',
        'valid', 'parse', 'encode', 'decode', 'hash', 'sign', 'crypt', 'pack', 'unpack', 'comp',
        'b64', 'bin', 'hex', 'sub', 'trim', 'pad', 'norm', 'conv', 'apply', 'handle',
        'dispatch', 'route', 'resolve', 'fetch', 'query', 'guard', 'probe', 'scan', 'trace', 'hook',
        'wrap', 'bind', 'link', 'reg', 'main', 'core', 'shared', 'local', 'common', 'util',
    ];

    private const TAILS = [
        'buffer', 'cache', 'store', 'pool', 'stack', 'queue', 'map', 'list', 'set', 'table',
        'tree', 'graph', 'ctx', 'state', 'machine', 'handler', 'provider', 'resolver', 'builder', 'factory',
        'wrapper', 'adapter', 'proxy', 'stub', 'trace', 'probe', 'marker', 'token', 'seed', 'salt',
        'hash', 'digest', 'cipher', 'stream', 'reader', 'writer', 'cursor', 'gen', 'clock', 'timer',
        'watch', 'scan', 'check', 'guard', 'shield', 'gate', 'lock', 'key', 'vault', 'box',
        'bin', 'trie', 'heap', 'ref', 'ptr', 'val', 'obj', 'item', 'node', 'elem',
        'attr', 'prop', 'meta', 'info', 'data', 'conf', 'env', 'sess', 'conn', 'sock',
        'pipe', 'chan', 'port', 'path', 'file', 'dir', 'url', 'uri', 'html', 'json',
        'xml', 'sql', 'db', 'tbl', 'query', 'filter', 'sort', 'page', 'view', 'form',
        'field', 'param', 'arg', 'opt', 'flag', 'stat', 'log', 'msg', 'err', 'str',
        'num', 'arr', 'idx', 'pos', 'len', 'size', 'cnt', 'sum', 'avg', 'min',
        'max', 'tmp', 'cur', 'prev', 'next', 'last', 'first', 'src', 'dst', 'util',
        'helper', 'core', 'global', 'internal', 'common', 'shared', 'local', 'remote', 'worker', 'agent',
    ];

    private const VERBS = [
        'get', 'set', 'make', 'build', 'do', 'run', 'exec', 'call', 'send', 'load',
        'save', 'read', 'write', 'open', 'close', 'init', 'reset', 'clear', 'flush', 'push',
        'pop', 'merge', 'split', 'join', 'find', 'check', 'valid', 'parse', 'encode', 'decode',
        'hash', 'sign', 'pack', 'norm', 'conv', 'apply', 'handle', 'route', 'resolve', 'fetch',
        'query', 'wrap', 'bind', 'reg', 'scan', 'trace', 'prepare', 'process', 'render', 'filter',
    ];

    public function __construct(private Salt $salt)
    {
        // salt 为空时改用随机 nonce：不同构建产生不同命名，避免"全部产物同构"的指纹；
        // salt 非空时保持确定性 —— 同一 salt 命名完全可复现，整套系统跨文件一致。
        if ($this->salt->isEmpty()) {
            $this->salt = new Salt(bin2hex(random_bytes(8)));
        }
    }

    /**
     * 已登记的保留名（含 `$` 前缀的变量名）。
     *
     * v1.1.8 新增：拟真变量名来自固定词池（HEADS × TAILS），而**多个注入层共用同一
     * 词池**——状态机层的状态变量（如 `$connCursor`）与运行时垃圾层的垃圾变量
     * （如 `$connCursor`）可能取到**同名**，后者一旦赋值就会覆盖前者：
     * 状态机的状态变量初值被垃圾语句改写 → 分派器 switch 到初始值以外的分支 →
     * 直接落到 default 退出 → **产物零输出且无任何报错**（实测约 1/120 的 salt 必现）。
     *
     * 登记后 `varName()` 会自动避开这些名字（换确定性变体重试），彻底消除跨层撞名。
     * 采用**实例级**而非静态表：多文件工程构建时，保留名不跨文件累积，
     * 「同 salt + 同文件集合 → 同产物」的可复现性不受影响。
     * @var array<string,true>
     */
    private array $reserved = [];

    /** @var array<string,string> 用途标签 => 已认领变量名（同标签恒同名，不同标签同实例内绝不重名） */
    private array $labelNames = [];

    /** @var array<string,true> 已被 varName() 认领过的变量名（避免不同标签生日悖论撞名） */
    private array $claimed = [];

    /** 登记一个不可再被 varName() 生成的变量名（如 `$connCursor`）。 */
    public function reserve(string $name): void
    {
        $n = ltrim(trim($name), '$');
        if ($n !== '') {
            $this->reserved['$' . $n] = true;
        }
    }

    /**
     * 拟真变量名：$cache_handler / $reqState / $userbuffer
     *
     * 词池组合有限（约数万种），同一实例下为 5~10 个不同标签取名字时存在生日悖论撞名：
     * 例如 EvalShell 的分片变量与最后的诱饵变量同名，诱饵赋值会把分片直接覆盖，
     * 导致运行期 gzinflate 失败、被 @ 吞掉后「rc=0 零输出静默退出」（ultra 自举实测命中）。
     * 故此处对同标签记忆同名、对首次生成的名字立即登记认领，保证同一 NameStyle 实例内
     * 不同标签得到的变量名两两不同；实例级状态不跨文件累积，可复现性不变。
     */
    public function varName(string $label): string
    {
        if (isset($this->labelNames[$label])) {
            return $this->labelNames[$label];
        }
        for ($i = 0; $i < 32; $i++) {
            $name = $this->makeVarName($i === 0 ? $label : $label . '|v' . $i);
            if (!isset($this->reserved[$name]) && !isset($this->claimed[$name])) {
                $this->claimed[$name] = true;
                $this->labelNames[$label] = $name;
                return $name;
            }
        }
        // 极端情况下（词池组合恰好全被占用）：追加确定性数字后缀兜底（同样避让已占用名）
        $base = ltrim($this->makeVarName($label), '$');
        for ($k = 0; $k < 64; $k++) {
            $cand = '$' . $base . '_' . ($k === 0
                ? $this->salt->deriveInt($label . '|sfx', 100, 999)
                : $this->salt->deriveInt($label . '|sfx|' . $k, 1000, 9999));
            if (!isset($this->reserved[$cand]) && !isset($this->claimed[$cand])) {
                $this->claimed[$cand] = true;
                $this->labelNames[$label] = $cand;
                return $cand;
            }
        }
        $name = '$' . $base . '_v_' . $this->salt->deriveHex($label . '|uniq', 8);
        $this->claimed[$name] = true;
        $this->labelNames[$label] = $name;
        return $name;
    }

    private function makeVarName(string $label): string
    {
        $h = $this->pick(self::HEADS, $label . '|h');
        $t = $this->pick(self::TAILS, $label . '|t');
        $style = $this->salt->deriveInt($label . '|st', 0, 2);
        if ($style === 0) {
            return '$' . $h . '_' . $t;
        }
        if ($style === 1) {
            return '$' . $h . ucfirst($t);
        }
        return '$' . $h . $t;
    }

    /**
     * 标记名：强制 snake_case，必然含 "_"。
     * 用途：AntiTamper 的"整行自剔除"标记 —— 含下划线即绝不出现在 base64 密文中。
     */
    public function markerName(string $label): string
    {
        $h = $this->pick(self::HEADS, $label . '|mh');
        $m = $this->pick(['chk', 'ref', 'pos', 'idx', 'ptr', 'off', 'seg', 'pad'], $label . '|mm');
        $t = $this->pick(self::TAILS, $label . '|mt');
        return '$' . $h . '_' . $m . '_' . $t;
    }

    /**
     * 拟真函数名：validate_handler / getCacheStore / build_query_table
     *
     * PHP 函数名【大小写不敏感】，而拟真词池能拼出 openLog / readFile / readDir /
     * hash_file / parse_str / filter_list / parse_url / closeLog 等与内建函数同名的
     * 标识符（v1.2.0 实测：ultra 档个别 salt 下生成 openLog 并被当作自定义函数调用，
     * 声明未生效时调用落到内建 openlog()，直接抛 ArgumentCountError 终止）。
     * 因此生成后必须避开所有当前已注册的函数名：命中则换确定性变体重试，同 salt
     * 仍完全可复现；极端情况下用带前缀的兜底名彻底切断撞名可能。
     */
    public function funcName(string $label): string
    {
        for ($i = 0; $i < 24; $i++) {
            $name = $this->makeFuncName($i === 0 ? $label : $label . '|f' . $i);
            if (!function_exists($name)) {
                return $name;
            }
        }
        return 'awa_' . $this->makeFuncName($label) . '_'
            . $this->salt->deriveInt($label . '|fnsfx', 100, 999);
    }

    private function makeFuncName(string $label): string
    {
        $v = $this->pick(self::VERBS, $label . '|fv');
        $n = $this->pick(self::TAILS, $label . '|fn');
        $h = $this->pick(self::HEADS, $label . '|fh');
        $style = $this->salt->deriveInt($label . '|fst', 0, 2);
        if ($style === 0) {
            return $v . '_' . $n;
        }
        if ($style === 1) {
            return $v . ucfirst($n);
        }
        return $h . '_' . $v . '_' . $n;
    }

    /** $GLOBALS 键名：_app_registry 风格（带前导下划线降低与业务键冲突概率） */
    public function globalKey(string $label): string
    {
        $h = $this->pick(self::HEADS, $label . '|gh');
        $t = $this->pick(self::TAILS, $label . '|gt');
        return '_' . $h . '_' . $t;
    }

    /** @param array<int,string> $pool */
    private function pick(array $pool, string $label): string
    {
        $n = count($pool);
        if ($n === 0) {
            return 'item';
        }
        $i = $this->salt->deriveInt($label, 0, $n - 1);
        // 纵深防御：即便派生值越界也强制夹取到合法下标，绝不返回 null。
        $i = max(0, min($n - 1, $i));
        return $pool[$i] ?? 'item';
    }
}
