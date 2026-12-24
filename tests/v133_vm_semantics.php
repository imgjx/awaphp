<?php
declare(strict_types=1);
/**
 * v1.3.3 VM 语义、跨文件协同与壳层作用域回归测试
 *
 * 覆盖本轮人工审查与 ultra 自举中定位并修复的问题：
 *   1. 数组展开 ...（字符串键保留、整数键重索引、字符串键覆盖、Traversable、非数组抛 Error）
 *   2. \u{...} 解码后紧跟字母/反斜杠（StringEncoder 游标越界吞字符）
 *   3. match 严格 === 比较 + 数组字面量内多个 match 不被 StatementSplitter 切碎
 *   4. 箭头函数返回类型 / 闭包 use (&$x) 引用捕获 / 引用参数闭包 MAKE_CLOSURE 模板
 *   5. 类常量半保留关键字名（const NEW / MATCH）与 C::NEW / self::MATCH
 *   6. 动态 switch case（case (1+2): / case $w:）
 *   7. isset(self::MAP[$k]) / isset(self::$arr[$k])
 *   8. 省略构造括号 new Foo / new $var
 *   9. 块内条件守卫具名引用参数函数（funcsplit 死循环根因：不得按匿名闭包回退、必须走 VM 函数表）
 *  10. 二进制程序大整数编码（PHP_INT_MAX / PHP_INT_MIN 等 64 位边界，zigzag 左移溢出错位）
 *  11. 运行时 __DIR__ / __FILE__ 指向产物而非源码目录；跨 VM 产物 require_once 原生去重
 *  12. INCLUDE_EMBED / INCLUDE_RT 语义（跨产物 require_once 第二次返回 true、无类重复声明）
 *  13. AntiTamper P3 shutdown 校验经 use 捕获哈希（函数/闭包内 include 不误判 exit(1)）
 *  14. CPV：hasClasses 不误判匿名类 / Foo::class；复杂左值 scoped EVAL 局部回退；
 *      abstract/final 修饰符、括号命名空间、外部 trait 跨文件协同
 *  15. 目录模式 high / ultra 多文件协同（命名空间、跨文件 trait、接口、require_once、__DIR__ 路径）
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$tmp = sys_get_temp_dir() . '/awa_vmsem_' . getmypid();
@mkdir($tmp, 0777, true);

$pass = 0;
$fail = 0;

function v_ok(string $m): void
{
    global $pass;
    $pass++;
    echo "  ✓ {$m}\n";
}

function v_no(string $m, string $why = ''): void
{
    global $fail;
    $fail++;
    echo "  ✗ {$m}" . ($why !== '' ? " —— {$why}" : '') . "\n";
}

// 加载核心 VM 类（其余支撑类按需注册）
foreach ([
    'src/Parser.php',
    'src/Support/StatementSplitter.php',
    'src/Salt.php',
    'src/Support/NameStyle.php',
    'src/Logger.php',
    'src/Config.php',
    'src/Vm/Op.php',
    'src/Vm/Compiler.php',
    'src/Vm/IncludeResolver.php',
    'src/Vm/RuntimeGenerator.php',
    'src/Vm/ClassPreservingVm.php',
] as $f) {
    require_once $root . '/' . $f;
}
spl_autoload_register(function (string $cls): void {
    global $root;
    $dirs = [
        'src/', 'src/Support/', 'src/ControlFlow/', 'src/Encode/', 'src/Optimize/',
        'src/Layer/', 'src/LogicTransform/', 'src/Function_/', 'src/Class_',
        'src/Variable/', 'src/Project/', 'src/Shell/',
    ];
    foreach ($dirs as $d) {
        $p = $root . '/' . $d . $cls . '.php';
        if (is_file($p)) {
            require_once $p;
            return;
        }
    }
});

/** 执行 PHP 文件并返回 [退出码, stdout+stderr]，每次使用新数组避免 exec 追加 */
function v_run(string $file, string $args = '', int $timeoutSec = 30): array
{
    global $php;
    $cmd = 'timeout ' . $timeoutSec . ' ' . escapeshellarg($php)
        . ' -d display_errors=1 ' . escapeshellarg($file)
        . ($args !== '' ? ' ' . $args : '') . ' 2>&1';
    $out = [];
    exec($cmd, $out, $rc);
    return [$rc, implode("\n", $out)];
}

function v_runCode(string $code, int $timeoutSec = 20): array
{
    global $tmp, $php;
    static $n = 0;
    $f = $tmp . '/run_' . ($n++) . '.php';
    file_put_contents($f, "<?php\n" . $code);
    $out = [];
    exec('timeout ' . $timeoutSec . ' ' . escapeshellarg($php) . ' -d display_errors=1 '
        . escapeshellarg($f) . ' 2>&1', $out, $rc);
    $out = array_values($out);
    return [$rc, implode("\n", $out)];
}

function v_vm(string $code, array $opts = []): array
{
    $art = (new VmRuntimeGenerator())->buildArtifact($code, $opts + [
        'baseDir' => sys_get_temp_dir(),
        'curFile' => sys_get_temp_dir() . '/vsem_src.php',
    ]);
    global $tmp;
    static $n = 0;
    $f = $tmp . '/vm_' . ($n++) . '.php';
    file_put_contents($f, $art['php']);
    return v_run($f, '', 20);
}

echo "=== 1) VM 直接编译语义等价（原生 vs 普通/状态机/平坦化 VM）===\n";

$vmCases = [
    'array_spread' => <<<'SRC'
$a = [5 => 'x', 'k' => 'v1', 9 => 'y'];
$b = ['k2' => 'v0', ...$a, 'k' => 'v2', 3 => 'z', ...new ArrayIterator(['it' => 'i', 0 => 't'])];
echo json_encode($b);
SRC,
    'match_strict_and_array' => <<<'SRC'
$m = [match(1) {'1' => 'bad', 1 => 'one', default => 'd'}, match('1') {1 => 'bad', '1' => 'str1', default => 'd'}, match(9) {1 => 'a', default => 'def'}];
$r = match(true) { 1 === '1' => 'loose', true => 'strict' };
echo json_encode($m), '|', $r;
SRC,
    'arrow_and_ref_capture' => <<<'SRC'
$mul = fn(int $x, int $f = 2): int => $x * $f;
$s = 10;
$acc = function (int $d) use (&$s): int { $s += $d; return $s; };
echo $mul(7), '|', $mul(3, 5), '|', $acc(5), '|', $s, '|', $acc(2), '|', $s;
SRC,
    'byref_closure_param' => <<<'SRC'
$log = [];
$f = function (&$a, $b = 10) use (&$log) { $a += $b; $log[] = $a; return $a * 2; };
$x = 5;
$r1 = $f($x, 3);
$r2 = $f($x);
class RefBox { public int $v = 4; public function run() { $g = function (&$n) { $n += $this->v; return $n; }; $z = 2; $r = $g($z); return $z . ':' . $r; } }
echo $x, '|', $r1, '|', $r2, '|', implode(',', $log), '|', (new RefBox)->run();
SRC,
    'class_const_keyword' => <<<'SRC'
class KC { const NEW = 11, MATCH = 22; private const MAP = ['a' => 5, 'empty' => []]; private static array $sm = ['x' => 9];
    public static function vals(string $k) { return [self::NEW, self::MATCH, isset(self::MAP[$k]), isset(self::$sm[$k])]; }
}
echo KC::NEW, '|', KC::MATCH, '|', json_encode(KC::vals('a')), '|', json_encode(KC::vals('none')), '|', json_encode(KC::vals('empty'));
SRC,
    'dynamic_switch_case' => <<<'SRC'
function dyn(int $w): string { switch ($w) { case (1+2): return 'three'; case $w + 4: return 'dyn7'; default: return 'd'; } }
echo dyn(3), '|', dyn(3), '|', dyn(99), '|', (function($n){switch($n){case (2+3):return 'five';default:return 'other';}})(5);
SRC,
    'parenless_new' => <<<'SRC'
class PN { public int $v = 42; }
$n = 'PN';
$a = new PN;
$b = new $n;
echo $a->v, '|', $b->v, '|', (new PN())->v;
SRC,
    'int64_boundaries' => <<<'SRC'
$vals = [0, 1, -1, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1, PHP_INT_MIN + 1, 4611686018427387903, -4611686018427387904, 4611686018427387904];
echo json_encode($vals), '|', (PHP_INT_MAX > 0 ? 'max_ok' : 'max_bad'), '|', (PHP_INT_MIN < 0 ? 'min_ok' : 'min_bad');
SRC,
    'spread_non_array_error' => <<<'SRC'
try { $x = 5; $y = [...$x]; echo 'no_throw'; } catch (\Error $e) { echo 'Error:', $e->getMessage(); }
SRC,
];

foreach ($vmCases as $name => $body) {
    [$rcN, $exp] = v_runCode($body);
    $modes = [
        'plain' => ['flatten' => false, 'stateMachine' => false],
        'sm'    => ['stateMachine' => true],
        'flat'  => ['flatten' => true],
    ];
    $bad = [];
    foreach ($modes as $mname => $mopts) {
        [$rcV, $got] = v_vm($body, $mopts);
        if ($rcV !== $rcN || $got !== $exp) {
            $bad[] = "{$mname}(rc={$rcV}:" . substr($got, 0, 120) . ")";
        }
    }
    $bad === []
        ? v_ok("VM 语义 {$name}（原生 rc={$rcN} 输出逐字节一致，三种 VM 模式）")
        : v_no("VM 语义 {$name}", "期望 [{$exp}]，异常 " . implode(', ', $bad));
}

echo "\n=== 2) 块内具名引用参数函数守卫（funcsplit 死循环根因）===\n";
$guardCode = <<<'SRC'
$out = [];
for ($i = 0; $i < 4; $i++) {
    if (!function_exists('guard_inc_' . 'demo')) { function guard_inc_demo(&$v) { $v++; return $v; } }
    $w = 5;
    guard_inc_demo($w);
    $w++;
    $out[] = $w;
}
echo implode(',', $out);
SRC;
// 注意函数名须为字面量（funcsplit 实际生成的是字面量 _fs 名）
$guardCode = str_replace("function_exists('guard_inc_' . 'demo')", "function_exists('guard_inc_demo')", $guardCode);
[$rcN, $exp] = v_runCode($guardCode);
[$rcV, $got] = v_vm($guardCode, ['flatten' => false, 'stateMachine' => false]);
($rcN === 0 && $rcV === $rcN && $got === $exp)
    ? v_ok("块内具名引用函数在 VM 函数表执行（输出 {$got}）")
    : v_no('块内具名引用函数守卫', "期望 [$exp] rc=$rcN，实得 [$got] rc=$rcV");

echo "\n=== 3) \\u{...} 解码游标与 min 档混淆 ===\n";
// 直接验证源码字符串在 min 档（经 StringEncoder 等解码路径）后与原生一致
$uCode = '$a = "\u{1F600}b\n"; $b = "\u{41}\\x"; echo strlen($a), "|", bin2hex($a), "|", bin2hex($b), "|", bin2hex("\u{4e2d}z\\n");';
[$rcN, $expU] = v_runCode($uCode);
$uIn = $tmp . '/u_in.php';
$uOut = $tmp . '/u_out.php';
file_put_contents($uIn, "<?php\n" . $uCode);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/entry.php') . ' -i ' . escapeshellarg($uIn)
    . ' -o ' . escapeshellarg($uOut) . ' --level=min --salt=u_dec --silence 2>&1');
[$rcO, $gotU] = is_file($uOut) ? v_run($uOut) : [255, 'NO_ARTIFACT'];
($rcO === $rcN && $gotU === $expU)
    ? v_ok('\\u{...} 后紧跟 b/\\x/z\\n 解码字节精确')
    : v_no('\\u{...} 解码', "期望 [$expU]，实得 [$gotU]");

echo "\n=== 4) 运行时魔术常量与跨 VM 产物 require_once ===\n";
$incBase = $tmp . '/inc_proj';
@mkdir("$incBase/src/sub", 0777, true);
@mkdir("$incBase/out/sub", 0777, true);
file_put_contents("$incBase/out/c.php", "<?php if(!class_exists('CrossVmOnce')){class CrossVmOnce{const V=77;}} \$GLOBALS['cvm_cnt']=(\$GLOBALS['cvm_cnt']??0)+1;\n");
$cA = '$dir = __DIR__ . "/.."; $r1 = require_once $dir . "/c.php"; $r2 = require_once $dir . "/c.php"; echo CrossVmOnce::V, "|", $r2, "|", __DIR__, "|", basename(__FILE__), "|", ($GLOBALS["cvm_cnt"] ?? 0);';
$cB = '$dir = __DIR__ . "/.."; require_once $dir . "/c.php"; echo "|", CrossVmOnce::V, "|", ($GLOBALS["cvm_cnt"] ?? 0);';
$artA = (new VmRuntimeGenerator())->buildArtifact($cA, ['baseDir' => "$incBase/src/sub", 'curFile' => "$incBase/src/sub/a.php"]);
$artB = (new VmRuntimeGenerator())->buildArtifact($cB, ['baseDir' => "$incBase/src/sub", 'curFile' => "$incBase/src/sub/b.php"]);
file_put_contents("$incBase/out/sub/a.php", $artA['php']);
file_put_contents("$incBase/out/sub/b.php", $artB['php']);
$runnerF = "$incBase/run_pair.php";
file_put_contents($runnerF, "<?php\nrequire '$incBase/out/sub/a.php'; echo \"\\n\"; require '$incBase/out/sub/b.php';\n");
[$rcM, $gotM] = v_run($runnerF);
$expM = '77|1|' . $incBase . '/out/sub|a.php|1' . "\n" . '|77|1';
($rcM === 0 && $gotM === $expM)
    ? v_ok('跨独立 VM 产物 require_once 去重 + __DIR__/__FILE__ 为产物自身路径')
    : v_no('跨产物 require_once / __DIR__', "期望 [$expM]，实得 [$gotM]");

echo "\n=== 5) AntiTamper 在函数/闭包作用域被 include 的 shutdown 回归 ===\n";
$at = new AntiTamper(new Salt('at-reg'), new Logger());
$wAt = $at->wrap("<?php\nfinal class AtScopeGuarded { const X = 123; }\n", ['segments' => 4, 'shutdown' => true, 'multipoint' => true]);
$atFile = $tmp . '/at_guarded.php';
file_put_contents($atFile, $wAt['code']);
$caller = $tmp . '/at_caller.php';
file_put_contents($caller, "<?php\nfunction loadGuarded(\$p) { require_once \$p; return true; }\nloadGuarded('$atFile');\n\$f = function() use (&\$p) { require_once \$p; };\n");
// 上面的闭包变量 $p 未定义会警告，换成干净闭包
file_put_contents($caller, "<?php\nfunction loadGuarded(\$p) { require_once \$p; return true; }\n\$f = function(\$q) { require_once \$q; return true; };\nloadGuarded('$atFile');\n\$f('$atFile');\nexit(0);\n");
[$rcAt, $outAt] = v_run($caller);
($rcAt === 0)
    ? v_ok('AntiTamper 产物经函数/闭包 require_once 加载并 exit(0) 返回 0')
    : v_no('AntiTamper 作用域 shutdown 误杀', "rc=$rcAt out=$outAt");
// 子进程类不残留本进程；确认无误报输出
($outAt === '') ? v_ok('AntiTamper 作用域测试无额外输出') : v_no('AntiTamper 额外输出', $outAt);

echo "\n=== 6) CPV：hasClasses 判定、局部 scoped EVAL、修饰符与括号命名空间 ===\n";
(ClassPreservingVm::hasClasses('<?php $a = new class { public $x = 1; }; echo 1;') === false
    && ClassPreservingVm::hasClasses('<?php $c = Foo\\Bar::class;') === false
    && ClassPreservingVm::hasClasses('<?php class RealOne {}') === true)
    ? v_ok('CPV hasClasses 不误判匿名类与 Foo::class，正确识别具名类')
    : v_no('CPV hasClasses 判定错误');

$cpvCode = <<<'SRC'
<?php
namespace Demo\Scoped {
    interface Mark { public function tag(): string; }
    abstract class BaseAbs { abstract public function tag(): string; public function base(): string { return 'B'; } }
    final class LayerThing extends BaseAbs implements Mark {
        private array $groups = [];
        public const KIND_A = 1;
        public function kind(int $n): int { return $n % 2; }
        public function tag(): string { return 'L'; }
        public function feed(array $nums): array {
            foreach ($nums as $n) { $this->groups[self::kind($n)][] = $n; }
            return $this->groups;
        }
        public function scopeInfo(): string { $cls = self::class; $u = __NAMESPACE__; return $u . ':' . get_class($this); }
    }
}
namespace {
    $o = new \Demo\Scoped\LayerThing();
    $g = $o->feed([1, 2, 3]);
    echo json_encode($g), '|', $o->base(), '|', $o->scopeInfo(), '|', ((new \ReflectionClass(\Demo\Scoped\LayerThing::class))->isFinal() ? 'final' : 'nofinal'), '|', ((new \ReflectionClass(\Demo\Scoped\BaseAbs::class))->isAbstract() ? 'abs' : 'noabs');
}
SRC;
file_put_contents($tmp . '/cpv_native.php', $cpvCode);
[$rcCN, $expC] = v_run($tmp . '/cpv_native.php');
$cpvOut = ClassPreservingVm::wrap($cpvCode, ['baseDir' => $tmp], new Salt('cpv-reg'));
if ($cpvOut === null) {
    v_no('CPV wrap 返回 null');
} else {
    file_put_contents($tmp . '/cpv_out.php', $cpvOut);
    [$rcCO, $gotC] = v_run($tmp . '/cpv_out.php');
    ($rcCO === $rcCN && $gotC === $expC)
        ? v_ok('CPV 复杂左值局部 scoped EVAL + abstract/final + 括号命名空间保持输出一致')
        : v_no('CPV 复杂用例输出不一致', "期望 [$expC]，实得 [$gotC]");
}

echo "\n=== 7) 目录模式多文件协同（high / ultra）===\n";
$projIn = $tmp . '/multi_in';
@mkdir("$projIn/lib", 0777, true);
@mkdir("$projIn/app", 0777, true);

file_put_contents("$projIn/lib/Contract.php", <<<'PHP'
<?php
namespace MultiDemo;
interface Contract { public function describe(): string; }
PHP
);
file_put_contents("$projIn/lib/GreetTrait.php", <<<'PHP'
<?php
namespace MultiDemo\Support;
trait GreetTrait {
    private string $greetPrefix = 'Hi';
    public function greet(string $who): string { return $this->greetPrefix . ':' . $who; }
}
PHP
);
file_put_contents("$projIn/lib/helpers.php", <<<'PHP'
<?php
namespace MultiDemo\Util;
function bump(int &$v, int $step): int { $v += $step; return $v; }
function tagName(): string { return 'multi'; }
PHP
);
file_put_contents("$projIn/lib/config.php", <<<'PHP'
<?php
return ['base' => 100, 'step' => 7, 'label' => 'cfg'];
PHP
);
file_put_contents("$projIn/app/Worker.php", <<<'PHP'
<?php
namespace MultiDemo\App;
use MultiDemo\Contract;
use MultiDemo\Support\GreetTrait;
use function MultiDemo\Util\bump;
use function MultiDemo\Util\tagName;
final class Worker implements Contract {
    use GreetTrait;
    public const KIND = 'wk';
    private int $total = 0;
    public function __construct(array $cfg) {
        $this->total = (int) $cfg['base'];
        bump($this->total, (int) $cfg['step']);
        for ($i = 1; $i <= 4; $i++) { \MultiDemo\Util\bump($this->total, $i); }
    }
    public function describe(): string {
        $cfg = require (__DIR__ . '/../lib/config.php');
        $groups = [];
        foreach ([1, 2, 3] as $n) { $groups[self::KIND . ($n % 2)][] = $n; }
        return tagName() . '|' . $this->greet('awa') . '|' . $this->total . '|' . $cfg['label'] . '|' . json_encode($groups);
    }
}
PHP
);
file_put_contents("$projIn/index.php", <<<'PHP'
<?php
require_once __DIR__ . '/lib/Contract.php';
require_once __DIR__ . '/lib/GreetTrait.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/app/Worker.php';
$cfg = require __DIR__ . '/lib/config.php';
$w = new \MultiDemo\App\Worker($cfg);
$cnt = 0;
for ($i = 0; $i < 3; $i++) { \MultiDemo\Util\bump($cnt, 3); }
echo $w->describe(), '|cnt=', $cnt, "\n";
exit(0);
PHP
);

[$rcPN, $expMulti] = v_run("$projIn/index.php");
foreach (['high', 'ultra'] as $lv) {
    $projOut = $tmp . '/multi_out_' . $lv;
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/entry.php')
        . ' --input=' . escapeshellarg($projIn) . ' --output=' . escapeshellarg($projOut)
        . ' --level=' . $lv . ' --salt=multi-' . $lv . '-reg --jobs=2 --silence 2>&1';
    $o = [];
    exec('timeout 300 ' . $cmd, $o, $rcB);
    $lintFails = 0;
    if ($rcB === 0) {
        foreach (glob("$projOut/{*.php,lib/*.php,app/*.php}", GLOB_BRACE) ?: [] as $pf) {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($pf) . ' 2>&1', $lo, $lrc);
            if ($lrc !== 0) { $lintFails++; }
        }
    }
    [$rcPO, $gotMulti] = $rcB === 0 && is_file("$projOut/index.php")
        ? v_run("$projOut/index.php", '', 30)
        : [255, 'BUILD_FAIL: ' . substr(implode("\n", $o), -300)];
    ($rcB === 0 && $lintFails === 0 && $rcPO === $rcPN && $gotMulti === $expMulti)
        ? v_ok("目录模式 {$lv} 多文件协同（类/trait/接口/函数引用/跨文件 require_once/__DIR__）逐字节一致且退出码一致")
        : v_no("目录模式 {$lv} 多文件协同失败", "build=$rcB lintFail=$lintFails runRc={$rcPO}，期望 [" . trim($expMulti) . "]，实得 [" . substr($gotMulti, 0, 300) . "]");
}

echo "\n=== 8) CPV + 类名混淆：trait self::私有常量/父类常量/静态方法与顶层 new ===\n";
$clsCode = <<<'SRC'
<?php
namespace SPReg;
interface IMk { public const IK = 'ifk'; }
trait TMix {
    private const TP = 'tcp';
    public function mix(): string {
        return self::CK . '/' . static::CK . '/' . self::m() . '/' . self::TP . '/' . parent::PC . '/' . IMk::IK;
    }
}
class PBase { public const PC = 'baseP'; public static function m(): string { return 'baseM'; } }
class Child extends PBase {
    use TMix;
    private const CK = 'childC';
    public static function m(): string { return 'childM'; }
    public function extra(): string { return namespace\tagS(); }
}
class SubChild extends Child { public const CK = 'subC'; }
function tagS(): string { return 'nsfn'; }
echo (new Child())->mix(), '|', (new SubChild())->mix(), '|', (new Child())->extra(), "\n";
exit(0);
SRC;
$clsIn = $tmp . '/cls_reg_in.php';
file_put_contents($clsIn, $clsCode);
[$rcClN, $expCl] = v_run($clsIn);
foreach (['high', 'ultra'] as $lv) {
    $clsOut = $tmp . "/cls_reg_out_{$lv}.php";
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/entry.php')
        . ' --input=' . escapeshellarg($clsIn) . ' --output=' . escapeshellarg($clsOut)
        . ' --level=' . $lv . ' --salt=cls-reg-' . $lv . ' --silence 2>&1';
    exec('timeout 180 ' . $cmd, $co, $rcCB);
    [$rcCR, $gotCl] = $rcCB === 0 && is_file($clsOut)
        ? v_run($clsOut, '', 20)
        : [255, 'BUILD_FAIL: ' . substr(implode("\n", $co), -300)];
    ($rcCB === 0 && $rcCR === $rcClN && $gotCl === $expCl)
        ? v_ok("单文件 {$lv} CPV 类名混淆 + trait self::/static::/namespace\\fn 与顶层 new 一致")
        : v_no("单文件 {$lv} CPV trait/常量用例失败", "期望 [$expCl]，实得 [" . substr($gotCl, 0, 300) . "]");
}

// ---------- 9. 目录模式跨文件 CPV：trait require 提升 / 构造器引用句柄解包 / 静态 LSB / 壳变量隔离 ----------
$s9 = $tmp . '/cpv_lsb_scope';
@mkdir($s9 . '/Parts', 0777, true);
@mkdir($s9 . '/config', 0777, true);
file_put_contents($s9 . '/Parts/T1.php', "<?php\nnamespace L9;\ntrait T1 { public function m1(): string { return 'm1'; } }\n");
file_put_contents($s9 . '/Parts/T2.php', "<?php\nnamespace L9;\ntrait T2 { public function m2(): int { return 42; } }\n");
file_put_contents($s9 . '/config/defaults.php', "<?php\nreturn ['input' => '', 'repeat' => 1];\n");
file_put_contents($s9 . '/config/extra.php', "<?php\nreturn ['k' => 'cfg9'];\n");
file_put_contents($s9 . '/Base.php', <<<'SRC'
<?php
namespace L9;
abstract class Base {
    protected static string $tag = 'base';
    public static function kind(): string { return static::$tag; }
}
SRC);
file_put_contents($s9 . '/Worker.php', <<<'SRC'
<?php
namespace L9;
require_once __DIR__ . '/Parts/T1.php';
require_once __DIR__ . '/Parts/T2.php';
final class Worker extends Base {
    use T1, T2;
    protected static string $tag = 'work';
    private array $data = [];
    private array $map = ['a' => 1, 'b' => 2, 'z' => null];
    public function __construct(array $o = []) {
        $defaults = require __DIR__ . '/config/defaults.php';
        $this->data = array_merge($defaults, $o);
    }
    public static function mk(array $p): self { return new self($p); }
    public function all(): array { return $this->data; }
    public function run(): string {
        $p = 'keepP'; $c = 'keepC'; $b = 'keepB'; $d = 'keepD'; $r = 'keepR'; $g = 'keepG';
        $extra = include __DIR__ . '/config/extra.php';
        unset($this->map['b']);
        $mchk = (isset($this->map['a']) ? '1' : '0') . (empty($this->map['z']) ? '1' : '0') . (isset($this->map['b']) ? '1' : '0') . count($this->map);
        return $this->m1() . ':' . $this->m2() . ':' . static::kind() . ':' . $this->data['input'] . ':'
            . $this->data['repeat'] . ':' . $extra['k'] . ':' . implode(',', [$p, $c, $b, $d, $r, $g]) . ':' . $mchk;
    }
}
SRC);
file_put_contents($s9 . '/index.php', <<<'SRC'
<?php
require_once __DIR__ . '/Parts/T1.php';
require_once __DIR__ . '/Parts/T2.php';
require_once __DIR__ . '/config/defaults.php';
require_once __DIR__ . '/Base.php';
require_once __DIR__ . '/Worker.php';
echo (new \L9\Worker())->run(), "\n";
echo \L9\Worker::mk(['input' => 'viaMk'])->run(), "\n";
echo \L9\Base::kind(), '/', \L9\Worker::kind(), "\n";
SRC);
[$rcS9N, $expS9] = v_run($s9 . '/index.php');
foreach (['high', 'ultra'] as $lv) {
    $outS9 = "{$s9}_out_{$lv}";
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/entry.php')
        . ' --input=' . escapeshellarg($s9) . ' --output=' . escapeshellarg($outS9)
        . ' --level=' . $lv . ' --salt=s9-cpv-' . $lv . ' --silence 2>&1';
    exec('timeout 180 ' . $cmd, $co9, $rcS9B);
    $lint9 = 0;
    if ($rcS9B === 0 && is_dir($outS9)) {
        $it9 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($outS9, FilesystemIterator::SKIP_DOTS));
        foreach ($it9 as $f9) {
            if ($f9->isFile() && $f9->getExtension() === 'php') {
                exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f9->getPathname()) . ' 2>&1', $lg9, $lrc9);
                if ($lrc9 !== 0) { $lint9++; }
            }
        }
    }
    [$rcS9R, $gotS9] = ($rcS9B === 0 && $lint9 === 0) ? v_run($outS9 . '/index.php', '', 30) : [255, 'BUILD_FAIL:' . substr(implode("\n", $co9), -300)];
    ($rcS9B === 0 && $lint9 === 0 && $rcS9R === $rcS9N && $gotS9 === $expS9)
        ? v_ok("目录模式 {$lv} CPV 碎片trait/构造解包/静态LSB/壳变量隔离 与原生一致")
        : v_no("目录模式 {$lv} CPV 综合用例失败", "期望 [" . json_encode($expS9) . "]，实得 [" . substr($gotS9, 0, 400) . "]");
}

// ============================================================================
// 10) 类内方法 by-ref 参数回写 / exec 输出与返回码回写 / 大数组高频栈操作
//     回归根因：CALLMETHOD 原生对象分支用 BINDARGS(null) 拆散 __vmref__ 句柄；
//     NATIVE_REF_POS 漏 'exec' 导致 AntiDebug 语法自检全灭；
//     MCENC 在 count>128 判断之前 serialize 大数组导致自举压栈 O(N²) 雪崩。
// ============================================================================
$s10 = $tmp . '/s10';
mkdir($s10, 0777, true);
file_put_contents($s10 . '/Runner.php', <<<'SRC'
<?php
namespace L10;
class Runner {
    private function collect($t, array &$vars): bool {
        if ($t !== '') { $vars[] = $t; return true; }
        return false;
    }
    private static function scollect(string $t, array &$vars): void { $vars[] = strtoupper($t); }
    public function run(): string {
        $vars = [];
        $this->collect('a', $vars);
        self::scollect('b', $vars);
        $code = -1; $out = [];
        exec('printf hello', $out, $code);
        $big = [];
        for ($i = 0; $i < 4000; $i++) { $big[] = ($i % 7); }
        $acc = 0;
        for ($j = 0; $j < 200; $j++) {
            $acc += $this->sumWindow($big, $j, $j + 5);
        }
        return json_encode([$vars, $code, $out, $acc, count($big), $big[3999]]);
    }
    private function sumWindow(array $arr, int $a, int $b): int {
        $s = 0;
        for ($i = $a; $i < $b; $i++) { $s += $arr[$i]; }
        return $s;
    }
}
SRC);
file_put_contents($s10 . '/index.php', <<<'SRC'
<?php
require_once __DIR__ . '/Runner.php';
echo (new \L10\Runner())->run(), "\n";
SRC);
[$rcS10N, $expS10] = v_run($s10 . '/index.php');
foreach (['high', 'ultra'] as $lv) {
    $outS10 = "{$s10}_out_{$lv}";
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/entry.php')
        . ' --input=' . escapeshellarg($s10) . ' --output=' . escapeshellarg($outS10)
        . ' --level=' . $lv . ' --salt=s10-refbig-' . $lv . ' --silence 2>&1';
    exec('timeout 180 ' . $cmd, $co10, $rcS10B);
    [$rcS10R, $gotS10] = ($rcS10B === 0) ? v_run($outS10 . '/index.php', '', 30) : [255, 'BUILD_FAIL:' . substr(implode("\n", $co10), -300)];
    ($rcS10B === 0 && $rcS10R === $rcS10N && $gotS10 === $expS10)
        ? v_ok("{$lv} 类内引用方法参数/exec回写/大数组高频栈操作一致")
        : v_no("{$lv} 引用与大数组栈用例失败", "期望 [" . json_encode($expS10) . "]，实得 [" . substr($gotS10, 0, 400) . "]");
}

echo "=== 16) while 内 continue / continue N 回填与嵌套循环混合 ===\n";
// 上游 v1.3.3 原始缺陷：compileWhile 只调用 patchBreaks，漏调 patchContinues，
// 导致 while 体内的 continue 编译成 JMP +0（顺序落入循环尾 $i=$end+1 等代码），
// 典型表现：LogicRewriter::hoistRange 在 $loop===null 分支里 continue 后 $i 被覆写、死循环。
$contSrc = <<<'SRC'
function w_test(array $tokens): array {
    $out = [];
    $i = 0;
    $n = count($tokens);
    $steps = 0;
    while ($i < $n) {
        $steps++;
        if ($steps > 200) { return ['BAIL', $i]; }
        $skip = ($tokens[$i] % 3 === 0);
        if ($skip) {
            $out[] = $tokens[$i] * 10;
            $i++;
            continue;
        }
        if ($tokens[$i] % 5 === 0) {
            $i++;
            continue 1;
        }
        $out[] = $tokens[$i];
        $i = $i + 1;
    }
    // 嵌套：内层 while 的 continue 与外层 foreach 的 continue 2
    $nest = [];
    foreach ([1, 2, 3] as $a) {
        $k = 0;
        while ($k < 5) {
            $k++;
            if ($k === 2) { continue; }
            if ($a === 2 && $k === 3) { continue 2; }
            $nest[] = "$a:$k";
        }
        $nest[] = "end$a";
    }
    // switch 内 continue 2 作用于外层 while（switch 不算 continue 层级）
    $sw = [];
    $m = 0;
    while ($m < 6) {
        $m++;
        switch ($m) {
            case 2: continue 2;
            case 4: break;
            default: $sw[] = $m;
        }
        $sw[] = "after$m";
    }
    return [$out, $nest, $sw, $steps];
}
echo json_encode(w_test([0,1,2,3,4,5,6,7,8,9,10]));
SRC;
[$rcNatC, $expCont] = v_runCode($contSrc);
$vmOptSets = [
    '普通 VM' => [],
    '闭包栈非JIT VM' => ['jit' => false],
    '状态机+超指令+combo VM' => ['stateMachine' => true, 'superIsa' => 3, 'combo' => 3, 'junk' => 50, 'selfcheck' => false],
];
foreach ($vmOptSets as $label => $vo) {
    [$rcVmC, $gotCont] = v_vm($contSrc, $vo);
    ($rcVmC === $rcNatC && $gotCont === $expCont)
        ? v_ok("while/continue N 语义一致（{$label}）")
        : v_no("while/continue N 不一致（{$label}）", "期望 {$expCont}，实得 {$gotCont}");
}
$cpvClsSrc = <<<'SRC'
<?php
class CRunCont {
    public function run(array $tokens): array {
        $out = []; $i = 0; $n = count($tokens); $steps = 0;
        while ($i < $n) {
            $steps++;
            if ($steps > 200) { return ['BAIL', $i]; }
            if ($tokens[$i] % 3 === 0) { $out[] = $tokens[$i] * 10; $i++; continue; }
            if ($tokens[$i] % 5 === 0) { $i++; continue 1; }
            $out[] = $tokens[$i];
            $i = $i + 1;
        }
        $sw = []; $m = 0;
        while ($m < 6) {
            $m++;
            switch ($m) {
                case 2: continue 2;
                case 4: break;
                default: $sw[] = $m;
            }
            $sw[] = "after$m";
        }
        return [$out, $sw, $steps];
    }
}
SRC;
$cpCpv = ClassPreservingVm::wrap($cpvClsSrc, ['stateMachine' => true, 'combo' => 3, 'junk' => 50, 'selfcheck' => false], new Salt('t-cont-cpv'));
if (is_string($cpCpv) && $cpCpv !== '') {
    $cpvNatSrc = $cpvClsSrc . "\necho json_encode((new CRunCont())->run([0,1,2,3,4,5,6,7,8,9,10]));";
    [$rcCpvNat, $expCpvC] = v_runCode(substr($cpvNatSrc, 5));
    [$rcC, $gotC] = v_runCode(substr($cpCpv, 5) . "\necho json_encode((new CRunCont())->run([0,1,2,3,4,5,6,7,8,9,10]));");
    ($rcC === $rcCpvNat && $gotC === $expCpvC)
        ? v_ok('CPV 类内 while/continue 一致')
        : v_no('CPV while/continue 不一致', "期望 {$expCpvC}，实得 {$gotC}");
} else {
    v_no('CPV while/continue 包装失败');
}

echo "=== 17) 非 JIT 栈编码（MCENC 闭包）大数组与引用元素 ===\n";
$mcSrc = <<<'SRC'
function mc_run(): array {
    $big = [];
    for ($i = 0; $i < 300; $i++) { $big[$i] = ($i * 7) % 13; }
    // 大数组循环内反复压栈：>128 元素走 O(1) 原值槽（flag=2），不走 serialize
    $sum = 0;
    for ($j = 0; $j < 50; $j++) { $sum += $big[$j] + count($big); }
    $x = 10; $y = 20;
    $refArr = [&$x, 'y' => &$y];
    $refArr[0] = 99;
    $mixed = [11, 'k' => 22, 33, 'm' => 44, 55];
    $big[] = 77;
    return [$big[0], $big[299], count($big), $big[300], $sum, $x, $y, $refArr[0], $mixed];
}
echo json_encode(mc_run());
SRC;
[$rcNatM, $expMc] = v_runCode($mcSrc);
foreach ([false, true] as $jitFlag) {
    [$rcVmM, $gotMc] = v_vm($mcSrc, ['jit' => $jitFlag, 'selfcheck' => false]);
    ($rcVmM === $rcNatM && $gotMc === $expMc)
        ? v_ok('MC 栈编码大数组/引用一致（jit=' . var_export($jitFlag, true) . '）')
        : v_no('MC 栈编码失败（jit=' . var_export($jitFlag, true) . '）', "期望 {$expMc}，实得 {$gotMc}");
}

echo "=== 18) trait 方法 EVAL_STMT 私有属性写的作用域绑定 ===\n";
// trait 方法编译时 curEvalScopeClass=null；旧 EVAL_STMT handler 在 scope 为 null 时
// 直接 Closure::bind(..., $eobj, null)，导致 eval 丢失类作用域，私有属性写抛
// Cannot access private property。修复：scope 为 null 且 $eobj 为对象时回退 get_class($eobj)。
$evTraitCode = <<<'SRC'
trait EvsScopeTrait {
    private array $sigCache = [];
    public function regOne(string $prefix, string $fname, array $names, array $refs, bool $variadic): array {
        $this->sigCache[$prefix . $fname] = ['names' => $names, 'refs' => $refs, 'variadic' => $variadic];
        return $this->sigCache;
    }
}
class EvsOwner { use EvsScopeTrait; }
SRC;
[$rcE0, $expEvT] = v_runCode($evTraitCode . "\necho json_encode((new EvsOwner())->regOne('Foo::','bar',['a'],[0=>true],false));");
$evCpv = ClassPreservingVm::wrap("<?php\n" . $evTraitCode, ['stateMachine' => true, 'combo' => 3, 'junk' => 20, 'superIsa' => 3, 'moduleDir' => ''], new Salt('t-evs-scope'));
if (is_string($evCpv) && $evCpv !== '') {
    [$rcEv1, $gotEvT] = v_runCode(substr($evCpv, 5) . "\necho json_encode((new EvsOwner())->regOne('Foo::','bar',['a'],[0=>true],false));");
    ($rcEv1 === $rcE0 && $gotEvT === $expEvT)
        ? v_ok('trait 方法 EVAL_STMT 私有属性动态键写作用域一致')
        : v_no('trait 方法 EVAL_STMT 私有属性写失败', "期望 {$expEvT}，实得 {$gotEvT}");
} else {
    v_no('trait EVAL_STMT CPV 包装返回 null');
}

echo "=== 19) DeclareHoist::reconcile 不误提取注释中的 declare() 文本 ===\n";
require_once $root . '/src/Support/DeclareHoist.php';
$dhIn = "<?php /* 守卫插入 */ namespace App; // declare() 内完全跳过\n\$x = 1; \$s = \"declare()\";";
$dhOut = DeclareHoist::reconcile($dhIn);
(strpos($dhOut, "declare();") === false && strpos($dhOut, 'declare() 内完全跳过') !== false && strpos($dhOut, 'namespace App;') !== false && substr_count($dhOut, 'namespace App;') === 1)
    ? v_ok('reconcile 只搬运真实序言 token，不碰注释/字符串中的 declare()')
    : v_no('reconcile 误改注释内容', $dhOut);

echo "=== 20) Lint 插值花括号深度与 php -l 权威裁决（消除 shell:vm 假回滚）===\n";
require_once $root . '/src/Support/Lint.php';
$lintGood = <<<'SRC'
<?php
namespace NsDemo {
    $a = 'x';
    $msg = "{$a}() cannot be called statically";
    $msg2 = "${a}";
    class C { public function f() { return "{$GLOBALS['k']}()"; } }
}
SRC;
// php -l 与 token parser 对嵌套/混用命名空间的真实结论一致：非法即 false
$lintBadNest = "<?php namespace A { namespace B {} }";
$lintBadMix  = "<?php namespace A; namespace B {}";
$gOk = Lint::ok($lintGood) && Lint::check($lintGood)['ok'];
$bOk = !Lint::ok($lintBadNest) && !Lint::check($lintBadNest)['ok'] && !Lint::ok($lintBadMix) && !Lint::check($lintBadMix)['ok'];
($gOk && $bOk)
    ? v_ok('Lint::ok 对 "{\$a}" 插值括号配对正确，坏命名空间仍被拦截且 php -l 复核一致')
    : v_no('Lint 形状检查不一致', 'good=' . var_export(Lint::check($lintGood), true));

echo "=== 21) DeclareHoist::split 支持无名 namespace {（守卫落在块内而非块外）===\n";
$spUnnamed = DeclareHoist::split("<?php namespace{require 1;}NAMESPACE L9{final class Z{}}\n");
$okSplit21 = str_ends_with($spUnnamed['prefix'], 'namespace{')
    && $spUnnamed['body'] === 'require 1;}NAMESPACE L9{final class Z{}}' . "\n";
$guardCode = DeclareHoist::split("<?php namespace { \$x = 1; } namespace App { \$y = 2; }\n");
$guardInjected = rtrim($guardCode['prefix']) . "\nif (!defined('OBA_TEST_ANON_NS')) { define('OBA_TEST_ANON_NS', 1); }\n" . $guardCode['body'];
exec(PHP_BINARY . ' -r ' . escapeshellarg('eval(' . var_export(substr($guardInjected, 5), true) . '); echo defined("OBA_TEST_ANON_NS") ? "OK" : "NO";') . ' 2>&1', $g21Out, $g21Rc);
($okSplit21 && $g21Rc === 0 && implode('', $g21Out) === 'OK')
    ? v_ok('DeclareHoist::split 对无名 namespace { 切分正确且守卫注入后语法/执行正常')
    : v_no('DeclareHoist::split 无名命名空间失败', var_export($spUnnamed, true) . ' out=' . implode("\n", $g21Out));

echo "=== 22) StatementSplitter 相邻 while 切分 + \$this->m(\$this->prop) 引用实参回写 ===\n";
require_once $root . '/src/Support/StatementSplitter.php';
require_once $root . '/src/Vm/ClassPreservingVm.php';
require_once $root . '/src/Vm/FunctionStubber.php';
$ssCode = <<<'SRC'
<?php
while ($a) {
    $x = 1;
}
// 注释里含反引号 `&$x` 与 while 字样
while (true) {
    break;
}
do {
    $y++;
} while ($y < 3);
SRC;
$ssToks = token_get_all($ssCode);
$ssBody = [];
foreach ($ssToks as $t) { if (is_array($t) && $t[0] === T_OPEN_TAG) continue; $ssBody[] = $t; }
$ssStmts = StatementSplitter::split($ssBody);
$ssCount = count($ssStmts);
$doOnly = token_get_all('<?php do { $y++; } while ($y < 3);');
$doBody = [];
foreach ($doOnly as $t) { if (is_array($t) && $t[0] === T_OPEN_TAG) continue; $doBody[] = $t; }
$doSplit = count(StatementSplitter::split($doBody)) === 1;
($ssCount === 3 && $doSplit)
    ? v_ok('StatementSplitter 不再把相邻 while 合并，且 do...while 仍保持为单条语句')
    : v_no('StatementSplitter 切分错误', 'ssCount=' . $ssCount . ' doSplit=' . var_export($doSplit, true));

$refPropSrc = <<<'SRC'
<?php
class RefPropBox {
    private array $main = [];
    public function run(): string {
        $stmt = ['x'];
        $this->helper($stmt, $this->main);
        return count($this->main);
    }
    private function helper(array $stmt, array &$code): void {
        $code[] = 1;
        $code[] = 2;
    }
}
SRC;
$rpWrap = ClassPreservingVm::wrap($refPropSrc, ['selfcheck' => false, 'jit' => false, 'inloop' => false], new Salt('rp-sem'));
$rpFile = $tmp . '/rp_cpv_test.php';
file_put_contents($rpFile, (string) $rpWrap);
exec(PHP_BINARY . ' -r ' . escapeshellarg('require $argv[1]; $b = new RefPropBox(); echo $b->run();') . ' ' . escapeshellarg($rpFile) . ' 2>&1', $rpOut, $rpRc);
$vcSem = new VmCompiler();
$progSem = $vcSem->compile('function sg(array &$code) { $code[] = 1; } $a = 1; $b = $a + 2;');
$rpSigOk = ($progSem['funcParams']['sg'][0][2] & 1) === 1 && count($progSem['main']) > 0;
($rpRc === 0 && implode('', $rpOut) === '2' && $rpSigOk)
    ? v_ok('$this->m($this->prop) 引用实参经 MAKE_REF_PROP 写穿属性且 parseParams/classParams 引用位正确')
    : v_no('引用属性实参/参数签名错误', 'run=' . implode('', $rpOut) . ' mainCnt=' . count($progSem['main']));

echo "=== 23) 跨 trait 未知签名方法引用左值实参 + 非引用实参零副作用 + 字面量 \$ / \\u 转义 ===\n";
$trRefSrc = <<<'SRC'
<?php
trait VsemRefTr {
    private function pushTwo(array $stmt, array &$code): void { $code[] = 10; $code[] = 20; }
}
class VsemRefBox {
    use VsemRefTr;
    private array $main = [];
    public function run(): int {
        $stmt = ['x'];
        $this->pushTwo($stmt, $this->main);
        // 非引用形参收到引用句柄兜底时也不得把对局部形参的写回穿透到 $this->main
        return count($this->main) * 100 + $this->nonRefSink($this->main);
    }
    public function nonRefSink(array $copy): int { $copy[] = 99; return count($copy); }
}
SRC;
$trWrap = ClassPreservingVm::wrap($trRefSrc, ['selfcheck' => false, 'jit' => false, 'inloop' => false], new Salt('tr-ref-vsem'));
$trFile = $tmp . '/tr_ref_cpv.php';
file_put_contents($trFile, (string) $trWrap);
exec(PHP_BINARY . ' -r ' . escapeshellarg('require $argv[1]; $b = new VsemRefBox(); echo $b->run();') . ' ' . escapeshellarg($trFile) . ' 2>&1', $trOut, $trRc);
$litCode = '$a = "cost: 5$"; $b = "a $ b"; $c = "\\u{41}BC|\\u{4F60}好尾"; echo json_encode([$a,$b,$c], JSON_UNESCAPED_UNICODE), "\\n";';
[$rcLitNat, $outLitNat] = v_runCode($litCode);
[$rcLitVm, $outLitVm] = v_vm($litCode, ['selfcheck' => false, 'jit' => false, 'inloop' => false]);
// 局部 Closure 的 by-ref 形参接收数组元素左值（VmRuntimeGenerator::remap 的 $re($program['main']) 同型）
$clRefCode = '$re = function (array &$seg): void { $seg["x"] = 7; }; $arr = ["main" => ["a" => 1]]; $re($arr["main"]); echo json_encode($arr);';
[$rcClNat, $outClNat] = v_runCode($clRefCode);
[$rcClVm, $outClVm] = v_vm($clRefCode, ['selfcheck' => false, 'jit' => false, 'inloop' => false, 'cpool' => false, 'symbols' => false]);
($trRc === 0 && implode('', $trOut) === '203' && $rcLitNat === $rcLitVm && $outLitNat === $outLitVm && $rcClNat === $rcClVm && $outClNat === $outClVm)
    ? v_ok('跨 trait $this->prop 引用写穿且非引用实参无副作用，字面量 $ 与 \\u 转义一致')
    : v_no('跨 trait 引用或字面量/闭包左值引用错误', 'trRun=' . implode('', $trOut) . " litVm={$outLitVm} litNat={$outLitNat} clVm={$outClVm} clNat={$outClNat}");

echo "=== 24) CPV self:: 调 trait 静态方法 + 跨文件引用返回函数 ===\n";
$stTraitSrc = <<<'SRC'
<?php
namespace VsemSt;
trait TFmt {
    public static function helper(): string { return 'H'; }
    public static function fmt(string $x): string { return self::helper() . strtoupper($x); }
}
class Box {
    use TFmt;
    public static function tag(): string { return 'T'; }
    public function run(): string { return self::fmt('ok') . static::tag(); }
}
SRC;
$stWrap = ClassPreservingVm::wrap($stTraitSrc, ['selfcheck' => false, 'jit' => false, 'inloop' => false, 'moduleDir' => ''], new Salt('st-self-vsem'));
$stFile = $tmp . '/st_self_cpv.php';
file_put_contents($stFile, (string) $stWrap);
exec(PHP_BINARY . ' -d display_errors=1 -r ' . escapeshellarg('require $argv[1]; echo (new \VsemSt\Box())->run();') . ' ' . escapeshellarg($stFile) . ' 2>&1', $stOut, $stRc);

// 端到端 high 多文件：FunctionSplitter 不得把 function & 内 return $l 拆成普通 _fs 调用，
// FunctionStubber 桩与跨文件 CALL_RR 需把引用写回函数内 static 数组。
$rrProj = $tmp . '/rrproj';
mkdir($rrProj, 0777, true);
file_put_contents($rrProj . '/lib.php', "<?php\nnamespace RrP;\nfunction &shared_items(): array { static \$l = ['a', 'b']; return \$l; }\n");
file_put_contents($rrProj . '/index.php', <<<'SRC'
<?php
require_once __DIR__ . '/lib.php';
namespace RrP;
$r = &\RrP\shared_items();
$r[] = 'z';
$fn = function () use (&$r): int { return count(\RrP\shared_items()); };
echo count(\RrP\shared_items()) . ':' . count($r) . ':' . $fn();
SRC
);
// 上面 index.php 混用了开标签后 namespace 声明位置——改成合法顺序
file_put_contents($rrProj . '/index.php', "<?php\nnamespace RrP;\nrequire_once __DIR__ . '/lib.php';\n\$r = &\\RrP\\shared_items();\n\$r[] = 'z';\necho count(\\RrP\\shared_items()) . ':' . count(\$r);\n");
$rrOutDir = $tmp . '/rrproj_out';
$entry = dirname(__DIR__) . '/entry.php';
exec(PHP_BINARY . ' ' . escapeshellarg($entry) . ' --input=' . escapeshellarg($rrProj) . ' --output=' . escapeshellarg($rrOutDir) . ' --level=high --jobs=1 --salt=vsem-rr > ' . escapeshellarg($tmp . '/rrbuild.log') . ' 2>&1', $rrBOut, $rrBRc);
exec(PHP_BINARY . ' -d display_errors=1 ' . escapeshellarg($rrOutDir . '/index.php') . ' 2>&1', $rrRunOut, $rrRunRc);
($stRc === 0 && implode('', $stOut) === 'HOKT' && $rrBRc === 0 && $rrRunRc === 0 && implode("\n", $rrRunOut) === '3:3')
    ? v_ok('CPV self::fmt 走真实 FQCN 桩，跨文件引用返回经桩/EVAL 写穿 static 数组')
    : v_no('self::trait 静态或跨文件引用返回失败', 'st=' . implode('', $stOut) . " rrB=$rrBRc rrRun=$rrRunRc out=" . implode('|', $rrRunOut));

echo "=== 25) 命名空间 const FQN + use const / 别名 + 跨文件 trait 适配 ===\n";
$ucProj = $tmp . '/ucproj';
mkdir($ucProj . '/sub', 0777, true);
file_put_contents($ucProj . '/consts.php', "<?php\nnamespace Uc\\Lib;\nconst K = 'k';\n");
file_put_contents($ucProj . '/traits.php', "<?php\nnamespace Uc\\Lib;\ntrait TA { public function m(): string { return 'A'; } }\ntrait TB { public function m(): string { return 'B'; } }\n");
file_put_contents($ucProj . '/index.php', "<?php\nnamespace Uc\\App;\nuse Uc\\Lib\\TA;\nuse Uc\\Lib\\TB;\nuse const Uc\\Lib\\K;\nuse const Uc\\Lib\\K as K2;\nrequire_once __DIR__ . '/consts.php';\nrequire_once __DIR__ . '/traits.php';\nclass C {\n    use TA, TB { TA::m insteadof TB; TB::m as bm; }\n    public function run(): string { return K . K2 . \$this->m() . \$this->bm(); }\n}\necho (new C())->run(), ':', (defined('Uc\\Lib\\K') && !defined('K') ? 'nsok' : 'nsbad'), \"\\n\";\n");
// 用子进程按文件运行原生脚本获得正确 require 基线
exec(PHP_BINARY . ' ' . escapeshellarg($ucProj . '/index.php') . ' 2>&1', $ucNatLines, $ucNatRc);
$ucNatStr = implode('', $ucNatLines);
$ucOutDir = $tmp . '/ucproj_out';
exec(PHP_BINARY . ' ' . escapeshellarg($entry) . ' --input=' . escapeshellarg($ucProj) . ' --output=' . escapeshellarg($ucOutDir) . ' --level=high --jobs=1 --salt=vsem-uc > ' . escapeshellarg($tmp . '/ucbuild.log') . ' 2>&1', $ucBOut, $ucBRc);
exec(PHP_BINARY . ' -d display_errors=1 ' . escapeshellarg($ucOutDir . '/index.php') . ' 2>&1', $ucRunLines, $ucRunRc);
$ucRunStr = implode('', $ucRunLines);
($ucNatRc === 0 && $ucNatStr === 'kkAB:nsok' && $ucBRc === 0 && $ucRunRc === 0 && $ucRunStr === $ucNatStr)
    ? v_ok('命名空间常量按 FQN 定义、use const 别名跨文件读取，CPV 外部 trait 适配正常')
    : v_no('命名空间常量/use const 失败', "nat=" . var_export($ucNatStr, true) . " run=" . var_export($ucRunStr, true) . " brc=$ucBRc rrc=$ucRunRc");

echo "\n=== 26) 赋值表达式栈形 + 属性数组下标赋值左值 + 方法引用返回写穿 ===\n";
$eaCode = '
$arr = ["k" => 1];
$x = ($arr["k"] = 9);
$a = 0; $b = 0; $c = ($a = $b = 7);
$p = 3; $q = ($p += 4);
class EaBox { public $v = 1; public array $cache = ["m" => 0]; private array $sub = ["k" => ["n" => 2]];
    public function &deref(string $k): array { $seg = &$this->sub[$k]; return $seg; }
    public function run(): string {
        return $this->cache["m"] = $this->cache["m"] + 5;
    }
}
$o = new EaBox();
$pr = ($o->v = 8);
$rv = $o->run();
echo $x, "|", json_encode($arr), "|", $c, "|", $a, "|", $b, "|", $q, "|", $p, "|", $pr, "|", $o->v, "|", $rv, "|", $o->cache["m"];
';
$eaNat = v_runCode($eaCode);
$eaVm = v_vm($eaCode, ['selfcheck' => false, 'jit' => false]);
($eaNat[0] === 0 && $eaVm[0] === 0 && $eaNat[1] === $eaVm[1] && $eaVm[1] === '9|{"k":9}|7|7|7|7|7|8|8|5|5')
    ? v_ok('表达式赋值 ($a[\'k\']=9)/链式/属性赋值与原生一致，$this->prop[$k] 左值原生编译')
    : v_no('表达式赋值/属性下标赋值不一致', 'nat=' . json_encode($eaNat) . ' vm=' . json_encode($eaVm));

$eaCpvCode = preg_replace('/echo \$x,/', '$seg = &$o->deref("k"); $seg["n"] = 42; $viaRef = $o->deref("k")["n"]; echo $viaRef, "|", $x,', $eaCode);
$eaCpvNat = v_runCode($eaCpvCode);
$eaCpv = ClassPreservingVm::wrap("<?php\n" . $eaCpvCode, ['selfcheck' => false, 'jit' => false, 'inloop' => false], new Salt('ea-cpv-26'));
$eaCpvRes = $eaCpv !== null ? v_runCode(preg_replace('/^\s*<\?php/', '', $eaCpv)) : [-1, 'wrap null'];
($eaCpvNat[0] === 0 && $eaCpvRes[0] === 0 && $eaCpvNat[1] === '42|9|{"k":9}|7|7|7|7|7|8|8|5|5' && $eaCpvRes[1] === $eaCpvNat[1])
    ? v_ok('CPV 下方法引用返回 function &deref 经 $seg = &$this->deref() 写穿数组元素')
    : v_no('CPV 方法引用返回写穿失败', 'nat=' . json_encode($eaCpvNat) . ' cpv=' . json_encode($eaCpvRes));

// SemanticRewriter 不得把关键字命名的类常量（const ECHO / PRINT / RETURN 的 T_ECHO 等 token）
// 误判为语句级 echo/print/return 而在 const 右侧插入 array_sum()/intdiv() 函数调用。
$kwSrc = "<?php class KwConstSem { const ECHO = 5; const PRINT = 3; const RETURN = 2; public function f() { return 9; } } echo KwConstSem::ECHO, KwConstSem::PRINT, KwConstSem::RETURN, (new KwConstSem)->f();";
$kwOk = true;
for ($ks = 0; $ks < 8; $ks++) {
    $cfg = new Config(['semantic' => true, 'semantic_strength' => 3]);
    $toks = (new SemanticRewriter(new Salt('kw-sem-' . $ks), new Logger()))->process(Parser::tokenize($kwSrc), $cfg);
    $code = '';
    foreach ($toks as $tt) { $code .= is_array($tt) ? $tt[1] : $tt; }
    $rf = $tmp . '/kw_const_' . $ks . '.php';
    file_put_contents($rf, $code);
    [$krc, $kout] = v_run($rf);
    if ($krc !== 0 || $kout !== '5329') { $kwOk = false; break; }
}
$kwOk ? v_ok('const ECHO/PRINT/RETURN 关键字常量名不被 SemanticRewriter 误判为语句产生函数调用')
      : v_no('关键字类常量名语义重写失败');

// 闭包/未知签名调用对左值实参做投机引用绑定时，若实参是字符串下标 $s[0]，
// MAKE_REF_EL 不得把字符串基值 $s 重置成数组（曾致 $s 变 [null]、返回空格判断全错）。
$strIdxCode = '
$s = "abc";
$w = fn (string $c) => $c !== "" && (ctype_alnum($c) || $c === "_" || $c === "$" || ord($c) >= 0x80);
$r1 = $w($s[0]);
$arr = ["k" => 1];
$rw = function (&$x) { $x = 99; };
$rw($arr["k"]);
echo json_encode($s), "|", json_encode($r1), "|", $s[0], "|", $arr["k"];
';
$siNat = v_runCode($strIdxCode);
$siVm = v_vm($strIdxCode, ['selfcheck' => false, 'jit' => false, 'inloop' => false]);
($siNat[0] === 0 && $siVm[0] === 0 && $siVm[1] === $siNat[1] && $siVm[1] === '"abc"|true|a|99')
    ? v_ok('字符串下标作闭包实参不被 MAKE_REF_EL 破坏，数组元素引用形参仍写穿')
    : v_no('字符串下标引用实参破坏基变量', 'nat=' . json_encode($siNat) . ' vm=' . json_encode($siVm));

// INDEX_SET 必须保留字符串基值的字符串语义（如 Salt::identifier 的 $id[0] = ...），
// 不得把字符串强转为数组 []（否则拼接出 '_Array' 并污染后续变量映射）。
$soCode = '
$orig = "abcdef012345";
$s = $orig;
if (ctype_digit("0")) { $s[0] = "h"; }
$t = "";
$t[2] = "x";
$obj = new stdClass(); $obj->k = "v";
echo $s, "|", $s[0], "|", $s[1], "|", $t, "|", $obj->k;
';
$soNat = v_runCode($soCode);
$soVm = v_vm($soCode, ['selfcheck' => false, 'jit' => false, 'inloop' => false]);
($soNat[0] === 0 && $soVm[0] === 0 && $soVm[1] === $soNat[1] && $soVm[1] === 'hbcdef012345|h|b|  x|v')
    ? v_ok('字符串下标赋值 $s[0]=... 保持字符串语义（INDEX_SET 不强转数组）')
    : v_no('字符串下标赋值失败', 'nat=' . json_encode($soNat) . ' vm=' . json_encode($soVm));

echo "\n===== 结果：通过 {$pass} / 失败 {$fail} =====\n";

function v_rmDir(string $dir): void
{
    if (!is_dir($dir)) { return; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}
v_rmDir($tmp);
exit($fail === 0 ? 0 : 1);
