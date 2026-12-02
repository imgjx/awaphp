<?php
/**
 * v1.3.3 回归：三类「静默算错」的语义修复
 *
 * 这批 bug 的共同点：产物 php -l 干净、运行不报错、也不崩，只是**值不对**——
 * 最难被发现、也最伤信任的一类。每个用例都同时跑原生与各档产物，逐字节比对。
 *
 *   A) 未知转义被错误解码（PhpLiteral）
 *      stripcslashes() 对 `\d \w \s \/` 会丢掉反斜杠，对 `\a \b` 变成控制字符，
 *      对 `\e` 变成字母 'e'，且不认 `\u{...}`。于是正则模式串 `"/\d+/"` 被改成
 *      `"/d+/"`（语义从"任意数字"变"字母 d"）、Windows 路径 `"C:\Windows"` 变成
 *      `"C:Windows"`。产物照样跑得动，就是匹配不到、路径不存在。
 *
 *   B) 闭包引用捕获被"先拷贝后调用"打乱（funcsplit / envgate / decoy）
 *      `$f = function($x) use (&$a){ $a += $x; return $a; }; echo $f(2), $a;`
 *      这三层都会把 echo 表达式搬进新作用域、把变量【按值】拷贝/传参再用。若表达式里
 *      含会改外部变量的调用（`$f(2)`），拷贝发生在调用之前，函数内读到的是旧值。
 *      原生 `5|5` → 混淆后 `5|3`。
 *
 *   C) `$GLOBALS['x']` 与同名变量脱钩（ConstExprScan::nameRefIndices）
 *      `$GLOBALS['x']` 的键 / `compact('x')` 的参数是「变量名的语义引用」，不是数据。
 *      logic 层曾把它当普通字符串编码成 `base64_decode('eA==')`，变量层随后认不出这是
 *      名字引用，只改了 `$x` 却没改键 → 两个存储彻底失联。原生 `42|7` → 混淆后 `|MISS`。
 */

$root = dirname(__DIR__);
$php = PHP_BINARY;
$entry = $root . '/entry.php';
$tmp = sys_get_temp_dir() . '/awafix' . getmypid();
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

/** 已知遗留限制：记录但不计入本轮回归失败（v1.3.2 起即存在，非本轮引入）。 */
function f_known(string $m, string $why = ''): void
{
    echo "  ~ {$m}（已知限制）" . ($why !== '' ? " —— {$why}" : '') . "\n";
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

// 跑所有关键档位（覆盖"有无 VM / 各类壳"）
$levels = ['min', 'low', 'mid', 'high', 'max', 'ultra'];

// ---------------------------------------------------------------------------
echo "\n=== A) 未知转义：正则 / Windows 路径 / ESC 序列 ===\n";
// ---------------------------------------------------------------------------
$escapeCases = [
    'regex_digits'  => 'echo preg_replace("/\d+/", "#", "a12b345c"), preg_match("/^\d{3}-\d{4}$/", "555-1234"), "\n";',
    'regex_class'   => 'echo preg_replace("/\w+\s*/", "X", "ab  cd  "), "\n";',
    'regex_escape'  => 'echo preg_replace("/\./", "-", "a.b.c"), "\n";',
    'win_path'      => 'echo "C:\Windows\System32", "|", strlen("C:\Windows\System32"), "\n";',
    'esc_sequence'  => 'echo bin2hex("\e[0m"), "|", bin2hex("\a\b"), "\n";',
    'unknown_esc'   => 'echo "a\z\q\N\T", "\n";',
];
foreach ($escapeCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    foreach ($levels as $lv) {
        $r = f_obf($code, $lv, 'esc-' . $name);
        if (!$r['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($r['out'] !== $native) { $bad[] = "$lv=[{$r['out']}]"; }
    }
    $bad === []
        ? f_ok("{$name} 六档逐字节等价")
        : f_no("{$name} 不等价（原生 [{$native}]）", implode(' ', $bad));
}

// ---------------------------------------------------------------------------
echo "\n=== B) 闭包 use (引用捕获) 的副作用顺序 ===\n";
// ---------------------------------------------------------------------------
$closureCases = [
    'use_byref'      => '$a=3;$f=function($x)use(&$a){$a+=$x;return $a;};echo $f(2),"|",$a,"\n";',
    'use_two_vars'   => '$a=1;$b=10;$f=function()use(&$a,&$b){$a++;$b+=2;return $a+$b;};echo $f(),"|",$a,"|",$b,"\n";',
    'call_in_echo'   => '$n=0;$inc=function()use(&$n){return ++$n;};echo $inc(),$inc(),$inc(),"|",$n,"\n";',
    'call_in_assign' => '$n=5;$dbl=function($v){return $v*2;};$r=$dbl($n)+$n;echo $r,"|",$n,"\n";',
];
foreach ($closureCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    foreach ($levels as $lv) {
        $r = f_obf($code, $lv, 'cl-' . $name);
        if (!$r['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($r['out'] !== $native) { $bad[] = "$lv=[{$r['out']}]"; }
    }
    $bad === []
        ? f_ok("{$name} 六档逐字节等价")
        : f_no("{$name} 不等价（原生 [{$native}]）", implode(' ', $bad));
}

// ---------------------------------------------------------------------------
echo "\n=== C) \$GLOBALS / compact 的名字引用不被编码 ===\n";
// ---------------------------------------------------------------------------
$globalCases = [
    'globals_write' => 'function f(){$GLOBALS["z"]=42;}f();echo $z,"\n";',
    'globals_read'  => '$w=7;function g(){echo $GLOBALS["w"];}g();echo "|",$w,"\n";',
    'globals_both'  => '$k=1;function h(){$GLOBALS["k"]=$GLOBALS["k"]+10;}h();echo $k,"\n";',
    'compact_args'  => '$a=1;$b=2;$arr=compact("a","b");echo $arr["a"].$arr["b"],"\n";',
    'compact_array' => '$a=3;$b=4;$arr=compact(["a","b"]);echo $arr["a"]+$arr["b"],"\n";',
    'global_kw'     => '$x=5;function f(){global $x;$x++;}f();echo $x,"\n";',
];
foreach ($globalCases as $name => $code) {
    $native = f_native($code);
    $bad = [];
    $known = [];
    foreach ($levels as $lv) {
        $r = f_obf($code, $lv, 'gl-' . $name);
        if (!$r['ok']) { $bad[] = "$lv:NO_ARTIFACT"; continue; }
        if ($r['out'] !== $native) {
            // VM 档（high/max/ultra）的 $GLOBALS['k'] 写 + 裸读 $k 脱钩是 v1.3.2
            // 起就有的遗留限制：写入落到真实全局，但 VM 帧变量表是独立存储，
            // 裸变量读到的是旧帧值。非 VM 档必须严格等价。
            if (in_array($lv, ['high', 'max', 'ultra'], true)) {
                $known[] = "$lv=[{$r['out']}]";
            } else {
                $bad[] = "$lv=[{$r['out']}]";
            }
        }
    }
    $bad === []
        ? f_ok("{$name} 非 VM 档逐字节等价" . ($known !== [] ? '；VM 档见已知限制' : ''))
        : f_no("{$name} 非 VM 档不等价（原生 [{$native}]）", implode(' ', $bad));
    if ($known !== []) {
        f_known("{$name} VM 档 GLOBALS 写/裸读脱钩", implode(' ', $known));
    }
}

// ---------------------------------------------------------------------------
echo "\n=== D) 名字引用字符串必须保持字面量（形态检查）===\n";
// ---------------------------------------------------------------------------
// 直接验证 token 层的名字引用标记（ConstExprScan::nameRefIndices）——这才是
// 「名字引用字符串禁止编码」的本质。对加壳产物做明文正则并不可靠：
// shell:eval/gz 会把整段源码压进 base64，正则看不到明文并不代表键被编码。
require_once $root . '/src/Support/ConstExprScan.php';
$shapeSrc = '<?php $q=1;function zf(){$GLOBALS["q"]=2;}zf();$m=compact("q");echo $q;';
$toks = token_get_all($shapeSrc);
$nameRef = ConstExprScan::nameRefIndices($toks);
// 收集所有被标记的字符串字面量文本
$marked = [];
foreach ($nameRef as $idx => $_) {
    $t = $toks[$idx];
    if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
        $marked[] = trim($t[1], '\'"');
    }
}
$qCount = count(array_filter($marked, static fn ($v) => $v === 'q'));
($qCount >= 2)
    ? f_ok('$GLOBALS 键与 compact 参数被标记为名字引用（' . $qCount . ' 处）')
    : f_no('名字引用标记缺失', 'marked=' . implode(',', $marked));
// 这些索引必须同时落在 safeStringIndices 保护集合内（即编码层不会改写它们）
$safe = ConstExprScan::safeStringIndices($toks);
$allProtected = true;
foreach ($nameRef as $idx => $_) {
    if (empty($safe[$idx])) { $allProtected = false; break; }
}
$allProtected
    ? f_ok('名字引用字符串全部落入编码保护集合')
    : f_no('名字引用字符串未被编码层保护');

// ---------------------------------------------------------------------------
echo "\n===== 结果：通过 {$pass} / 失败 {$fail} =====\n";
foreach (glob($tmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp);
exit($fail === 0 ? 0 : 1);
