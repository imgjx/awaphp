<?php
/**
 * v1.3.3 回归（第二轮）：bug 9 / 10 / 11 + 零 eval 构建
 *
 * 第一轮见 v133_fixes.php（转义 / 闭包引用 / $GLOBALS 名字引用）。
 * 本轮针对的是**更隐蔽**的一类：产物能跑、能过 php -l，但保护形同虚设，
 * 或者（更糟）值悄悄算错。
 *
 *   9) EnvGate 在方法体里退化成「编译期常量」
 *      旧实现：方法体内的门闩条件是 `(((PHP_VERSION_ID>>8)^K)&1)`。
 *      PHP_VERSION_ID 与 K 都是编译期常量 → 整个门闩可在构建期折成 if(true)，
 *      php -l 看得到，静态分析一折就穿。而框架代码（控制器 / Service / 模型方法）
 *      几乎全在方法里 → 保护形同虚设。
 *      修复：方法体内改用运行期动态探针 hrtime(true)（单调纳秒时钟）。
 *
 *  10) Decoy 的「恒真条件」里有两条其实不恒真
 *      ① `date('Y') > 1990..2025` —— 绑定墙钟：系统时间早于阈值 → 条件为假
 *         → 走进诱饵分支输出假值。任何测试机 / 容器快照 / 未对时的服务器都会中招。
 *      ② `$probe < PHP_INT_MAX` —— 用户变量恰好是 PHP_INT_MAX 时为假。
 *      修复：两条都改成**结构上恒真**（与具体取值无关）。
 *
 *  11) transformRange 递归时丢失上下文状态
 *      tryUnaryNot / tryCompare / tryBool 递归调用 transformRange 时每次
 *      `new LogicCtx()` 从零数括号 → 子区间不知道自己处于
 *      const / 参数默认值 / 属性默认值 / declare 之中。
 *      旧实现靠「递归时 transformNumbers=false」这一个参数把数字改写挡在门外，
 *      属于**用参数掩盖了上下文丢失**。
 *      修复：完整 token 流上单遍算出逐位置标注，递归时按子区间切片继承。
 *
 *  12) 零 eval 构建
 *      构建期不得对用户上传源码调用 eval() —— 在线混淆服务 = 免费 webshell 注入器。
 *      断言：src/ 下不存在「构建期 eval」（产物运行期的 eval 壳不算）。
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$entry = $root . '/entry.php';
$tmp = sys_get_temp_dir() . '/awafix2' . getmypid();
@mkdir($tmp, 0777, true);

$pass = 0;
$fail = 0;

function f_ok(string $m): void
{
    global $pass;
    $pass++;
    echo "  ✓ {$m}\n";
}

function f_no(string $m, string $why = ''): void
{
    global $fail;
    $fail++;
    echo "  ✗ {$m}" . ($why !== '' ? " —— {$why}" : '') . "\n";
}

function f_native(string $code): string
{
    global $php, $tmp;
    $f = $tmp . '/n' . md5($code) . '.php';
    file_put_contents($f, "<?php\n" . $code);
    return trim((string) shell_exec($php . ' ' . escapeshellarg($f) . ' 2>&1'));
}

/** @return array{ok:bool,out:string,artifact:string} */
function f_obf(string $code, string $level, string $salt): array
{
    global $php, $entry, $tmp;
    $tag = md5($code . $level . $salt);
    $in = $tmp . '/i' . $tag . '.php';
    $out = $tmp . '/o' . $tag . '.php';
    file_put_contents($in, "<?php\n" . $code);
    shell_exec($php . ' ' . escapeshellarg($entry)
        . ' -i ' . escapeshellarg($in) . ' -o ' . escapeshellarg($out)
        . ' --level=' . $level . ' --salt=' . $salt . ' --silence 2>&1');
    if (!is_file($out)) {
        return ['ok' => false, 'out' => 'NO_ARTIFACT', 'artifact' => ''];
    }
    $artifact = (string) file_get_contents($out);
    $run = trim((string) shell_exec($php . ' ' . escapeshellarg($out) . ' 2>&1'));
    return ['ok' => true, 'out' => $run, 'artifact' => $artifact];
}

/** 只用 min 档（无壳、无 VM）看产物原文形态 */
function f_obf_min(string $code, string $salt = 'shape'): array
{
    return f_obf($code, 'min', $salt);
}

$levels = ['min', 'low', 'mid', 'high', 'max', 'ultra'];

// ---------------------------------------------------------------------------
echo "\n=== 9) EnvGate：方法体内不得退化成编译期常量 ===\n";
// ---------------------------------------------------------------------------
$gateSrc = <<<'PHP'
<?php
function f() { $x = 1; echo "A:", $x, "\n"; }
class C { public function m() { $y = 2; echo "B:", $y, "\n"; } }
$g = function() { $z = 3; echo "C:", $z, "\n"; };
f(); (new C)->m(); $g();
PHP;

$r = f_obf_min($gateSrc, 'gate');
if (!$r['ok']) {
    f_no('EnvGate 样例构建', $r['out']);
} else {
    $art = $r['artifact'];
    // 旧形态：(((PHP_VERSION_ID>>8)^K)&1)
    $legacy = preg_match('/PHP_VERSION_ID\s*>>\s*8/', $art) === 1;
    $legacy
        ? f_no('方法体门闩仍用 PHP_VERSION_ID（编译期常量）')
        : f_ok('方法体门闩不含 PHP_VERSION_ID>>8 编译期常量形态');

    // 运行期动态探针：hrtime(true)
    $dyn = preg_match('/hrtime\s*\(\s*true\s*\)/', $art) === 1;
    $dyn
        ? f_ok('方法体门闩使用运行期动态探针 hrtime(true)')
        : f_no('方法体门闩未见 hrtime(true)', substr($art, 0, 300));
}

// 方法体内门闩在六档下输出必须逐字节一致
$native = f_native('function f(){$x=1;echo "A:",$x,"\n";} f();');
$bad = [];
foreach ($levels as $lv) {
    $rr = f_obf('function f(){$x=1;echo "A:",$x,"\n";} f();', $lv, 'g9');
    if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
    if ($rr['out'] !== $native) { $bad[] = "$lv=[{$rr['out']}]"; }
}
$bad === []
    ? f_ok('方法体内门闩六档逐字节等价')
    : f_no('方法体内门闩输出不等价（原生 [{$native}]）', implode(' ', $bad));

// 顶层嵌套块（if / while）不是函数作用域 —— 必须仍用文件级动态探针，
// 不得误判成"方法体"（旧实现用 brace 深度一刀切）。
$blkSrc = '<?php if (true) { $t = 4; echo "T:", $t, "\n"; }';
$r = f_obf_min($blkSrc, 'blk');
if (!$r['ok']) {
    f_no('顶层嵌套块样例构建', $r['out']);
} else {
    // 顶层嵌套块应拿到文件级探针（版本/时间/反调试/include 四件套之一）
    $hasFileProbe = preg_match('/PHP_VERSION_ID|get_included_files|extension_loaded/', $r['artifact']) === 1;
    $hasFileProbe
        ? f_ok('顶层嵌套块仍走文件级环境探针（未被误判为方法体）')
        : f_no('顶层嵌套块未使用文件级探针', substr($r['artifact'], 0, 300));
}
$nativeBlk = f_native('if(true){$t=4;echo "T:",$t,"\n";}');
$bad = [];
foreach ($levels as $lv) {
    $rr = f_obf('if(true){$t=4;echo "T:",$t,"\n";}', $lv, 'g9b');
    if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
    if ($rr['out'] !== $nativeBlk) { $bad[] = "$lv=[{$rr['out']}]"; }
}
$bad === []
    ? f_ok('顶层嵌套块门闩六档逐字节等价')
    : f_no('顶层嵌套块门闩输出不等价', implode(' ', $bad));

// ---------------------------------------------------------------------------
echo "\n=== 10) Decoy 的「恒真条件」必须结构恒真 ===\n";
// ---------------------------------------------------------------------------
$r = f_obf_min('<?php $a = 1; echo $a, "\n";', 'dec');
if (!$r['ok']) {
    f_no('Decoy 样例构建', $r['out']);
} else {
    $art = $r['artifact'];
    // 旧形态①：绑定墙钟的年份阈值
    $wall = preg_match('/date\s*\(\s*[\'"]Y[\'"]\s*\)/', $art) === 1
        && preg_match('/(1[89]\d\d|20\d\d)\s*(<|>|<=|>=)/', $art) === 1;
    $wall
        ? f_no('Decoy 仍存在绑定墙钟的恒真条件（date(\'Y\') 与年份阈值）')
        : f_ok('Decoy 不再用 date(\'Y\') + 年份阈值做「恒真」');

    // 旧形态②：与 PHP_INT_MAX 比较（PHP_INT_MAX < PHP_INT_MAX 为假）
    $imax = preg_match('/PHP_INT_MAX/', $art) === 1;
    $imax
        ? f_no('Decoy 仍存在 PHP_INT_MAX 边界条件')
        : f_ok('Decoy 不再用 PHP_INT_MAX 边界做「恒真」');
}

// 语义侧：诱饵分支必须永远输出与真分支相同的值
$decoyCases = [
    'int_max'   => '$v = PHP_INT_MAX; echo $v, "\n";',
    'year_like' => '$v = 1999; echo $v, "\n";',
    'zero'      => '$v = 0; echo $v, "\n";',
    'neg'       => '$v = -1; echo $v, "\n";',
];
foreach ($decoyCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    foreach ($levels as $lv) {
        $rr = f_obf($code, $lv, 'd10-' . $name);
        if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($rr['out'] !== $native) { $bad[] = "$lv=[{$rr['out']}]"; }
    }
    $bad === []
        ? f_ok("decoy {$name} 六档逐字节等价")
        : f_no("decoy {$name} 不等价（原生 [{$native}]）", implode(' ', $bad));
}

// ---------------------------------------------------------------------------
echo "\n=== 11) transformRange 递归继承上下文状态 ===\n";
// ---------------------------------------------------------------------------
// 11a) 常量上下文里不得出现函数调用（编译期致命错误）
//      const / 参数默认值 / 属性默认值 / case 标签 / static 初始化
$constCases = [
    'const_plain'  => 'const A = 5; echo A, "\n";',
    'const_cmp'    => 'const A = (1 < 2) ? 7 : 9; echo A, "\n";',
    'param_def'    => 'function f($x = 3) { return $x; } echo f(), "\n";',
    'prop_def'     => 'class K { public $p = 4; } $k = new K(); echo $k->p, "\n";',
    'case_label'   => '$x = 1; switch ($x) { case (1^0): echo "one", "\n"; break; }',
    'static_init'  => 'class L { public static $s = 6; } echo L::$s, "\n";',
];
foreach ($constCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    foreach ($levels as $lv) {
        $rr = f_obf($code, $lv, 'c11-' . $name);
        if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($rr['out'] !== $native) { $bad[] = "$lv=[{$rr['out']}]"; }
    }
    $bad === []
        ? f_ok("常量上下文 {$name} 六档逐字节等价")
        : f_no("常量上下文 {$name} 不等价（原生 [{$native}]）", implode(' ', $bad));
}

// 11b) 递归子区间里的数字若被改写，必须用常量安全形态（纯位运算，无函数调用）
//      const 上下文内的数字不得出现 strlen/md5/base64 之类函数调用
$r = f_obf_min('<?php const A = 123; echo A, "\n";', 'c11b');
if (!$r['ok']) {
    f_no('const 数字样例构建', $r['out']);
} else {
    $art = $r['artifact'];
    // const A = ... 的值部分不得含函数调用
    $ok = preg_match('/const\s+\w+\s*=\s*[^;]*\b(strlen|md5|sha1|base64_decode|base64_encode|crc32|ord|chr)\s*\(/i', $art) !== 1;
    $ok
        ? f_ok('const 值内无函数调用（常量安全形态）')
        : f_no('const 值内出现函数调用', substr($art, 0, 400));
}

// 11c) 比较 / 布尔的改写必须保持原语义（含 NAN / 短路）
$logicCases = [
    'cmp_lt'    => '$a=1;$b=2;echo ($a<$b)?"L":"G","\n";',
    'cmp_gt'    => '$a=3;$b=2;echo ($a>$b)?"L":"G","\n";',
    'cmp_lte'   => '$a=2;$b=2;echo ($a<=$b)?"L":"G","\n";',
    'cmp_gte'   => '$a=2;$b=2;echo ($a>=$b)?"L":"G","\n";',
    'nan_gt'    => '$n=NAN;$b=1;echo ($n>$b)?"L":"G","\n";',
    'nan_gte'   => '$n=NAN;$b=1;echo ($n>=$b)?"L":"G","\n";',
    'nan_lt'    => '$n=NAN;$b=1;echo ($n<$b)?"L":"G","\n";',
    'nan_lte'   => '$n=NAN;$b=1;echo ($n<=$b)?"L":"G","\n";',
    'bool_and'  => '$a=1;$b=0;echo ($a&&$b)?"L":"G","\n";',
    'bool_or'   => '$a=0;$b=1;echo ($a||$b)?"L":"G","\n";',
    'bool_xor'  => '$a=1;$b=0;echo ($a xor $b)?"L":"G","\n";',
    'not_op'    => '$a=0;echo (!$a)?"L":"G","\n";',
    'not_arr'   => '$a=[];echo (!$a)?"L":"G","\n";',
    'not_obj'   => '$a=new stdClass();echo (!$a)?"L":"G","\n";',
];
foreach ($logicCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    foreach ($levels as $lv) {
        $rr = f_obf($code, $lv, 'l11-' . $name);
        if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($rr['out'] !== $native) { $bad[] = "$lv=[{$rr['out']}]"; }
    }
    $bad === []
        ? f_ok("逻辑 {$name} 六档逐字节等价")
        : f_no("逻辑 {$name} 不等价（原生 [{$native}]）", implode(' ', $bad));
}

// 11d) 短路语义：&& / || 的右操作数**不得被无条件求值**
//      isset($a) && $a->k —— 若 a 不存在，右操作数本不该被求值；
//      旧形态 ((A!=false)+(B!=false))===2 会无条件求值 B → 未定义属性警告。
$shortCircuit = 'if (!isset($a)) { echo "none", "\n"; } else { echo $a->k, "\n"; }';
$native = f_native($shortCircuit);
$bad = [];
foreach ($levels as $lv) {
    $rr = f_obf($shortCircuit, $lv, 'sc11');
    if (!$rr['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
    if ($rr['out'] !== $native) { $bad[] = "$lv=[{$rr['out']}]"; }
}
$bad === []
    ? f_ok('短路语义（isset 守卫）六档逐字节等价')
    : f_no('短路语义被破坏（原生 [{$native}]）', implode(' ', $bad));

// ---------------------------------------------------------------------------
echo "\n=== 12) 构建期零 eval ===\n";
// ---------------------------------------------------------------------------
// 扫描 src/ 下**真正调用** eval() 的地方。
// 注意：不能用字符串搜索 `eval(` —— 产物里那些 "@eval(gzinflate(...))" 是
// **运行期壳代码的字符串字面量**，由混淆器生成到产物里，不在构建期执行。
// 词法层判定才准确：只有真正的 eval() 调用才是 T_EVAL token。
$buildTimeEval = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
foreach ($rii as $f) {
    if (!$f->isFile() || $f->getExtension() !== 'php') {
        continue;
    }
    $p = $f->getPathname();
    $rel = substr($p, strlen($root) + 1);
    // src/Vm/runtime.php 是**产物运行期**的 VM 解释器：它的 eval 是给目标机器
    // 执行产物字节码用的，不在构建期求值用户代码。
    // 其余文件一律不允许出现 eval() 调用 —— 那才是构建期 eval。
    $runtimeOk = ($rel === 'src/Vm/runtime.php');
    if ($runtimeOk) {
        continue;
    }
    $tokens = @token_get_all((string) file_get_contents($p));
    foreach ($tokens as $idx => $t) {
        if (is_array($t) && $t[0] === T_EVAL) {
            $buildTimeEval[] = $rel . ':' . $t[2];
        }
    }
}
$buildTimeEval === []
    ? f_ok('src/ 下无构建期 eval（仅剩产物运行期的壳层 eval）')
    : f_no('src/ 下仍存在构建期 eval', implode(', ', $buildTimeEval));

// ---------------------------------------------------------------------------
echo "\n===== 结果：通过 {$pass} / 失败 {$fail} =====\n";
foreach (glob($tmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp);
exit($fail === 0 ? 0 : 1);
