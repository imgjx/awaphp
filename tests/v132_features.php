<?php
/**
 * v1.3.2 回归：最外层变量内容编码（--var-pack，默认开）
 *
 * 目标是"廉价"：把全局作用域赋值右侧的字符串拆成常量拼接，PHP 编译期折叠，
 * 运行期零指令。因此本测试检查的不是"看不清"，而是三件更要紧的事：
 *
 *   A) 确实拆了（产物出现 `.` 拼接，且原始完整明文不再连续出现）；
 *   B) 拆完仍然逐字节等价（含引号 / 反斜杠 / 换行 / 中文 / emoji / NUL）；
 *   C) 不该拆的地方一个都没碰（函数体、类体、闭包体、常量表达式、数组键）。
 *
 * 另外锁定：--no-var-pack 必须彻底关闭；同 salt 两次构建必须完全一致
 * （var-pack 的拆分点由 salt 派生，不能引入随机指纹）。
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$entry = $root . '/entry.php';
$tmp = sys_get_temp_dir() . '/awavp' . getmypid();
@mkdir($tmp, 0777, true);

$pass = 0;
$fail = 0;

function t_ok(string $m): void
{
    global $pass;
    $pass++;
    echo "  ✓ {$m}\n";
}

function t_no(string $m, string $why = ''): void
{
    global $fail;
    $fail++;
    echo "  ✗ {$m}" . ($why !== '' ? " —— {$why}" : '') . "\n";
}

function norm(string $s): string
{
    $out = [];
    foreach (preg_split('/\r?\n/', $s) as $ln) {
        if (preg_match('/PHP (Warning|Notice|Deprecated)/i', $ln)) {
            continue;
        }
        $ln = preg_replace('#/[^\s:()]+\.php#', '<FILE>', $ln);
        $out[] = $ln;
    }
    return implode("\n", $out);
}

function runNative(string $code): string
{
    global $php, $tmp;
    $f = $tmp . '/n' . md5($code) . '.php';
    file_put_contents($f, "<?php\n" . $code);
    $o = shell_exec($php . ' ' . escapeshellarg($f) . ' 2>&1');
    return norm((string) $o);
}

/** @return array{ok:bool,out:string,artifact:string,log:string} */
function runCli(string $code, string $extra = ''): array
{
    global $php, $entry, $tmp;
    $tag = md5($code . $extra . microtime(true));
    $in = $tmp . '/i' . $tag . '.php';
    $out = $tmp . '/o' . $tag . '.php';
    file_put_contents($in, "<?php\n" . $code);
    $log = (string) shell_exec($php . ' ' . escapeshellarg($entry)
        . ' --input=' . escapeshellarg($in)
        . ' --output=' . escapeshellarg($out)
        . ' ' . $extra . ' --salt=v132salt --silence 2>&1');
    $artifact = is_file($out) ? (string) file_get_contents($out) : '';
    if ($artifact === '') {
        return ['ok' => false, 'out' => 'NO_ARTIFACT', 'artifact' => '', 'log' => $log];
    }
    $o = (string) shell_exec($php . ' ' . escapeshellarg($out) . ' 2>&1');
    return ['ok' => true, 'out' => norm($o), 'artifact' => $artifact, 'log' => $log];
}

// ---------------------------------------------------------------------------
echo "\n=== A) 拆分确实发生（散装模式：string 层关闭，拼接形态可见）===\n";
// ---------------------------------------------------------------------------
$srcA = <<<'PHP'
$cfg = ['name' => 'production cluster', 'key' => 'A1B2C3D4'];
echo $cfg['name'], '|', $cfg['key'], "\n";
PHP;
$r = runCli($srcA);
if (!$r['ok']) {
    t_no('散装构建', $r['log']);
} else {
    (substr_count($r['artifact'], '.') > 0 && strpos($r['artifact'], "'production cluster'") === false)
        ? t_ok('顶层数组值已拆为常量拼接，完整明文不再连续出现')
        : t_no('未观察到拼接', substr($r['artifact'], 0, 200));
    ($r['out'] === runNative($srcA)) ? t_ok('输出与原生逐字节一致') : t_no('输出不一致', $r['out']);
    (strpos($r['artifact'], "'name'") !== false)
        ? t_ok('数组键保持原样（不拆键）')
        : t_no('数组键被误拆');
}

// 直接看形态：'pro'.'duction' 这类相邻字面量必须成对出现
$probe = "<?php\n\$title = 'abcdefghij';\necho \$title, \"\\n\";\n";
file_put_contents($tmp . '/probe.php', $probe);
$pf = $tmp . '/probe.out.php';
shell_exec($php . ' ' . escapeshellarg($entry) . ' -i ' . escapeshellarg($tmp . '/probe.php')
    . ' -o ' . escapeshellarg($pf) . ' --salt=shape1 --silence 2>&1');
$shape = is_file($pf) ? (string) file_get_contents($pf) : '';
(preg_match("/'[^']*'\s*\.\s*[\"']/", $shape) === 1)
    ? t_ok('产物出现「字面量 . 字面量」拼接形态')
    : t_no('未出现拼接形态', substr($shape, 0, 160));

// ---------------------------------------------------------------------------
echo "\n=== B) 逐字节等价（含转义 / 多字节 / 控制字符）===\n";
// ---------------------------------------------------------------------------
$cases = [
    'plain'      => '$s = "hello world"; echo $s, "\n";',
    'quotes'     => '$s = "it\'s a \"quoted\" \\backslash"; echo $s, "\n";',
    'newline'    => '$s = "line1\nline2\ttabbed"; echo $s, "\n";',
    'cjk'        => '$s = "中文配置项：数据库连接串"; echo $s, "\n";',
    'emoji'      => '$s = "解锁🔓混淆器🚀awa"; echo $s, "\n";',
    'hex'        => '$s = "\x41\x42\x43\x00end"; echo bin2hex($s), "\n";',
    'unicode'    => '$s = "\u{4F60}\u{597D}"; echo $s, "\n";',
    'dollar'     => '$s = \'price $100 {not} interpolation\'; echo $s, "\n";',
    'slashes'    => '$s = \'C:\\Windows\\System32\\\\path\'; echo $s, "\n";',
    'long'       => '$s = str_repeat("abcdefghij", 12); echo md5($s), "\n";',
    'concat'     => '$s = "aaa" . "bbb" . "ccc"; echo $s, "\n";',
    'concatEq'   => '$s = "prefix"; $s .= "suffix-more"; echo $s, "\n";',
    'arrIndex'   => '$a = []; $a["k"] = "value-here"; echo $a["k"], "\n";',
    'objProp'    => '$o = new stdClass(); $o->p = "prop-value"; echo $o->p, "\n";',
    'nestedArr'  => '$a = ["x" => ["y" => "deep-value"]]; echo $a["x"]["y"], "\n";',
    'interp'     => '$n = "N"; $s = "value-$n-end"; echo $s, "\n";',
];
foreach ($cases as $name => $code) {
    $native = runNative($code);
    $obf = runCli($code);
    if (!$obf['ok']) {
        t_no("{$name} 构建失败", $obf['log']);
        continue;
    }
    ($obf['out'] === $native) ? t_ok("{$name} 等价") : t_no("{$name} 不等价", $native . ' <> ' . $obf['out']);
}

// ---------------------------------------------------------------------------
echo "\n=== C) 不该拆的地方一个都没碰 ===\n";
// ---------------------------------------------------------------------------
$scopeSrc = <<<'PHP'
const TOP_CONST = 'const-value-keep';
function withDefault($a = 'param-default-keep') { return $a; }
class Holder {
    public $prop = 'member-default-keep';
    const CLS_CONST = 'class-const-keep';
    public function m() { return 'method-body-keep'; }
}
$fn = function () { return 'closure-body-keep'; };
$arrow = fn() => 'arrow-body-keep';
echo withDefault(), TOP_CONST, Holder::CLS_CONST, (new Holder)->m(), $fn(), $arrow(), "\n";
PHP;
$r = runCli($scopeSrc);
if (!$r['ok']) {
    t_no('作用域样例构建', $r['log']);
} else {
    foreach ([
        'const 声明'          => "'const-value-keep'",
        '形参默认值'          => "'param-default-keep'",
        '类属性默认值'        => "'member-default-keep'",
        '类常量'              => "'class-const-keep'",
        '方法体'              => "'method-body-keep'",
        '闭包体'              => "'closure-body-keep'",
        '箭头函数体'          => "'arrow-body-keep'",
    ] as $label => $needle) {
        (strpos($r['artifact'], $needle) !== false)
            ? t_ok("{$label}保持原样")
            : t_no("{$label}被改写");
    }
    ($r['out'] === runNative($scopeSrc)) ? t_ok('作用域样例输出一致') : t_no('作用域样例输出不一致', $r['out']);
}

// match 键 / switch case 不该被拆成表达式（键值语义）
$matchSrc = <<<'PHP'
$k = 'b';
$r = match($k) { 'a' => 'alpha', 'b' => 'beta-value', default => 'other' };
echo $r, "\n";
switch ($k) { case 'b': echo 'hit-b', "\n"; break; }
PHP;
$r = runCli($matchSrc);
if (!$r['ok']) {
    t_no('match 样例构建', $r['log']);
} else {
    ($r['out'] === runNative($matchSrc)) ? t_ok('match / switch 等价') : t_no('match / switch 不等价', $r['out']);
}

// ---------------------------------------------------------------------------
echo "\n=== D) 开关行为 ===\n";
// ---------------------------------------------------------------------------
$srcD = '$v = "disable-me-please"; echo $v, "\n";';
$off = runCli($srcD, '--no-var-pack');
if (!$off['ok']) {
    t_no('--no-var-pack 构建', $off['log']);
} else {
    // 注意：decoy 层会做引号翻转（'x' → "x"），故只断言"完整明文仍连续存在"
    (strpos($off['artifact'], 'disable-me-please') !== false)
        ? t_ok('--no-var-pack 完全关闭（原文保留）')
        : t_no('--no-var-pack 仍发生改写');
    ($off['out'] === runNative($srcD)) ? t_ok('--no-var-pack 输出一致') : t_no('--no-var-pack 输出不一致');
}
$few = runCli($srcD, '--var-pack-segments=2');
($few['ok'] && $few['out'] === runNative($srcD)) ? t_ok('--var-pack-segments=2 输出一致') : t_no('--var-pack-segments=2 异常', $few['log']);

// 同 salt 复现：去掉生成时间注释行后逐字节一致
$a1 = runCli($srcD);
$a2 = runCli($srcD);
$strip = static fn (string $s): string => preg_replace('/生成时间[^\n]*/', '', $s) ?? $s;
($a1['ok'] && $a2['ok'] && $strip($a1['artifact']) === $strip($a2['artifact']))
    ? t_ok('同 salt 两次构建产物一致（可复现）')
    : t_no('同 salt 产物不一致');

// ---------------------------------------------------------------------------
echo "\n=== E) 各等级档位仍然等价 ===\n";
// ---------------------------------------------------------------------------
$levelSrc = <<<'PHP'
$app = ['env' => 'production-environment', 'dsn' => 'mysql:host=127.0.0.1;dbname=shop'];
$rows = [];
for ($i = 0; $i < 5; $i++) { $rows[] = ['id' => $i, 'label' => 'item-' . $i]; }
echo $app['env'], '|', count($rows), '|', $rows[4]['label'], "\n";
PHP;
$native = runNative($levelSrc);
foreach (['min', 'low', 'mid', 'high'] as $lv) {
    $r = runCli($levelSrc, '--level=' . $lv);
    if (!$r['ok']) {
        t_no("level={$lv} 构建失败", $r['log']);
        continue;
    }
    ($r['out'] === $native) ? t_ok("level={$lv} 等价") : t_no("level={$lv} 不等价", $r['out']);
    (strpos($r['artifact'], '<?php') === 0) ? t_ok("level={$lv} 产物以 <?php 开头") : t_no("level={$lv} 产物头异常");
}

// ---------------------------------------------------------------------------
echo "\n=== F) 重复混淆（--repeat=2）不破坏语义 ===\n";
// ---------------------------------------------------------------------------
$r = runCli('$x = ["a" => "repeat-value"]; echo $x["a"], "\n";', '--repeat=2');
($r['ok'] && $r['out'] === runNative('$x = ["a" => "repeat-value"]; echo $x["a"], "\n";'))
    ? t_ok('repeat=2 等价')
    : t_no('repeat=2 不等价/构建失败', $r['log']);

// ---------------------------------------------------------------------------
echo "\n===== 结果：通过 {$pass} / 失败 {$fail} =====\n";
foreach (glob($tmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp);
exit($fail === 0 ? 0 : 1);
