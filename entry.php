<?php
/**
 * 嗷呜awaのphp混淆 — CLI 主程序入口
 *
 * 负责：解析命令行参数与配置文件，编排混淆流程，输出结果并做 php -l 校验。
 * 底层核心逻辑全部位于 src/。
 */

declare(strict_types=1);

// ============ 工具信息配置区 ============
define('OBFUSCATOR_NAME',    '嗷呜awaのphp混淆器');
define('OBFUSCATOR_VERSION', '1.3.4');
define('OBFUSCATOR_AUTHOR',  'awa');

// ============ 加载核心库 ============
$root = __DIR__;
foreach ([
    'src/Salt.php',
    'src/ShellBinding.php',
    'src/SemanticRewriter.php',
    'src/Support/Random.php',
    'src/Support/NameGenerator.php',
    'src/Support/NameStyle.php',
    'src/Support/TokenScan.php',
    'src/Support/DeclareHoist.php',
    'src/Support/ConstExprScan.php',
    'src/Support/Utf8.php',
    'src/Support/PhpLiteral.php',
    'src/Confrontation/ConfrontRng.php',
    'src/Support/DynamicSymbols.php',
    'src/Logger.php',
    'src/Support/BuildReport.php',
    'src/Support/Lint.php',
    'src/Support/LoopScanTrait.php',
    'src/Config.php',
    'src/Parser.php',
    'src/Support/ExprEval.php',
    'src/Validator.php',
    'src/ShellProtector.php',
    'src/Obfuscator.php',
    'src/Variable/VariableObfuscator.php',
    'src/Variable/TopVarPacker.php',
    'src/Function_/FunctionObfuscator.php',
    'src/Function_/FunctionCallEncoder.php',
    'src/Class_/ClassObfuscator.php',
    'src/String/StringEncoder.php',
    'src/Number/NumberEncoder.php',
    'src/Encode/HtmlEncoder.php',
    'src/Encode/GzEncoder.php',
    'src/Optimize/CommentRemover.php',
    'src/Optimize/DeadCodeInjector.php',
    'src/Optimize/Whitespace.php',
    'src/Optimize/StatHook.php',
    'src/Junk/GeneralJunk.php',
    'src/Optimize/OpcacheCompiler.php',
    'src/Token/TokenObfuscator.php',
    'src/Layer/LayerRegistry.php',
    'src/Layer/LayerDescriptor.php',
    'src/Layer/CodeInjector.php',
    'src/Watermark/Copyright.php',
    'src/Support/StatementSplitter.php',
    'src/Support/PhpVersion.php',
    'src/ControlFlow/GotoObfuscator.php',
    'src/ControlFlow/StateMachine.php',
    'src/ControlFlow/ControlFlowObfuscator.php',
    'src/ControlFlow/VirtualMachine.php',
    'src/Vm/Op.php',
    'src/Vm/Compiler.php',
    'src/Vm/RuntimeGenerator.php',
    'src/Vm/FunctionStubber.php',
    'src/Vm/IncludeResolver.php',
    'src/Vm/ModuleLinker.php',
    'src/Vm/VmBytecodeJunk.php',
    'src/Vm/VmFakeFog.php',
    'src/Vm/VmProbeMatrix.php',
    'src/Vm/VmIsa.php',
    'src/Vm/VmSuperIsa.php',
    'src/ControlFlow/EvalShell.php',
    'src/ControlFlow/AntiDebug.php',
    'src/ControlFlow/AntiHookEval.php',
    'src/ControlFlow/LicenseGuard.php',
    'src/ControlFlow/AntiTamper.php',
    'src/ControlFlow/AntiStrip.php',
    'src/ControlFlow/JunkFunctions.php',
    'src/AntiDetect/StringRuntimeAssembler.php',
    'src/AntiAst/IdentityExpr.php',
    'src/AntiAst/AntiAst.php',
    'src/LogicTransform/LogicRewriter.php',
    'src/LogicTransform/ConstFolder.php',
    'src/Support/ConstEval.php',
    'src/LogicTransform/FunctionSplitter.php',
    'src/LogicTransform/DecoyBranches.php',
    'src/LogicTransform/EnvGate.php',
    'src/Project/SymbolTable.php',
    'src/Project/ProjectBuilder.php',
] as $f) {
    require_once $root . '/' . $f;
}

// ============ CLI 参数解析 ============
function obf_parse_args(array $argv): array
{
    $map = [
        '-i' => 'input', '-o' => 'output', '-c' => 'config',
    ];
    $out = [];
    // 等级短旗标：-min / -low / -mid / -high / -max / -ultra -> level=<name>
    static $LEVEL_FLAGS = ['-min' => 'min', '-low' => 'low', '-mid' => 'mid', '-high' => 'high', '-max' => 'max', '-ultra' => 'ultra'];
    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $a = $argv[$i];
        if (isset($LEVEL_FLAGS[$a])) {
            $out['level'] = $LEVEL_FLAGS[$a];
            continue;
        }
        // 显式关闭默认开启的布尔开关（--no-<flag> => <flag>=false）
        if ($a === '--no-vm-link-modules') {
            $out['vm_link_modules'] = false;
            continue;
        }
        if ($a === '--no-vm-cpool') {
            $out['vm_cpool'] = false;
            continue;
        }
        if ($a === '--no-vm-symbols') {
            $out['vm_symbols'] = false;
            continue;
        }
        if ($a === '--no-shell-shield') {
            $out['shell_shield'] = false;
            continue;
        }
        if ($a === '--inline-each-layer') {
            $out['inline_each_layer'] = true;
            continue;
        }
        if ($a === '--no-inline-each-layer') {
            $out['inline_each_layer'] = false;
            continue;
        }
        // v1.2.4 逐壳层激进变换（--logic-shell= 由通用 --key=value 解析）
        if ($a === '--no-logic-shell') {
            $out['logic_shell'] = false;
            continue;
        }
        if ($a === '--logic-wild') {
            $out['logic_wild'] = true;
            continue;
        }
        if ($a === '--no-logic-wild') {
            $out['logic_wild'] = false;
            continue;
        }
        // 循环内轻量注入（默认开，纯提速项）：大循环里只注入运算符级恒等
        if ($a === '--no-logic-loop-light' || $a === '--no-logic-loop-hoist') {
            $out['logic_loop_light'] = false;
            $out['logic_loop_hoist'] = false;
            continue;
        }
        if ($a === '--logic-loop-light' || $a === '--logic-loop-hoist') {
            $out['logic_loop_light'] = true;
            $out['logic_loop_hoist'] = true;
            continue;
        }
        if (preg_match('/^--logic-loop-threshold=(\d+)$/', $a, $mm)) {
            $out['logic_loop_threshold'] = (int) $mm[1];
            continue;
        }
        // v1.2.5 编译时优化 / 函数型打散：等级旗标同时把总开关打开，
        // 否则用户只给等级而漏了开关会静默不生效。
        if ($a === '--const-fold') {
            $out['const_fold'] = true;
            continue;
        }
        if ($a === '--no-const-fold') {
            $out['const_fold'] = false;
            continue;
        }
        // v1.2.8：构建期纯计算循环折叠（默认开；关掉后 20 万次循环不再被构建期求值）
        if ($a === '--no-loop-fold') {
            $out['loop_fold'] = false;
            continue;
        }
        if ($a === '--func-split') {
            $out['func_split'] = true;
            continue;
        }
        if ($a === '--no-func-split') {
            $out['func_split'] = false;
            continue;
        }
        // v1.2.6 多变恒真三分支诱饵
        if ($a === '--decoy') {
            $out['decoy'] = true;
            continue;
        }
        if ($a === '--no-decoy') {
            $out['decoy'] = false;
            continue;
        }
        // v1.3.0 运行时环境门闩（版本 / 时间 / 反调试 / include）
        if ($a === '--envgate') {
            $out['envgate'] = true;
            continue;
        }
        if ($a === '--no-envgate') {
            $out['envgate'] = false;
            continue;
        }
        if (preg_match('/^--envgate-max=(\d+)$/', $a, $mm)) {
            $out['envgate_max'] = (int) $mm[1];
            continue;
        }
        foreach (['version', 'time', 'debug', 'include'] as $__probe) {
            if ($a === '--no-envgate-' . $__probe) {
                $out['envgate_' . $__probe] = false;
                continue 2;
            }
            if ($a === '--envgate-' . $__probe) {
                $out['envgate_' . $__probe] = true;
                continue 2;
            }
        }
        // v1.3.0 状态机：case 标签写成「运行期基址 + 偏移」
        if ($a === '--sm-dynamic-case') {
            $out['sm_dynamic_case'] = true;
            continue;
        }
        if ($a === '--no-sm-dynamic-case') {
            $out['sm_dynamic_case'] = false;
            continue;
        }
        // v1.3.0 logic 低成本积木（十进制分块 + 位运算，替代 strlen(md5())）
        if ($a === '--logic-cheap') {
            $out['logic_cheap'] = true;
            continue;
        }
        if ($a === '--no-logic-cheap') {
            $out['logic_cheap'] = false;
            continue;
        }
        if ($a === '--no-vm-combo') {
            $out['vm_combo'] = 0;
            continue;
        }
        if ($a === '--no-vm-super-isa') {
            $out['vm_super_isa'] = 0;
            continue;
        }
        if ($a === '--no-vm-isa-split') {
            $out['vm_isa_split'] = 1;
            continue;
        }
        if ($a === '--vm-isa-split') {
            $out['vm_isa_split'] = 2;
            continue;
        }
        if ($a === '--no-vm-jit') {
            $out['vm_jit'] = false;
            continue;
        }
        if ($a === '--no-vm-inloop') {
            $out['vm_inloop'] = false;
            continue;
        }
        if ($a === '--no-vm-selfcheck') {
            $out['vm_selfcheck'] = false;
            continue;
        }
        if ($a === '--no-vm-runtime-logic') {
            $out['vm_runtime_logic'] = false;
            continue;
        }
        if ($a === '--no-sm-opaque') {
            $out['sm_opaque'] = false;
            continue;
        }
        if ($a === '--no-confrontation-llm') {
            $out['confrontation_llm'] = false;
            continue;
        }
        if ($a === '--no-newline-poison') {
            $out['newline_poison'] = false;
            continue;
        }
        if ($a === '--no-mutual-comments') {
            $out['mutual_comments'] = false;
            continue;
        }
        // 预设默认开启的"可运行性"基线（见 src/config.presets.php 的 $FRAMEWORK_SAFE）。
        // 目标代码确为封闭世界（纯库 / 单文件脚本 / 不继承框架基类）时可关掉，
        // 让属性名与参数名也参与重命名，换取更高强度。
        if ($a === '--no-var-keep-props') {
            $out['var_keep_props'] = false;
            continue;
        }
        if ($a === '--no-var-keep-params') {
            $out['var_keep_params'] = false;
            continue;
        }
        // v1.3.2 最外层变量内容编码（默认开）：顶层赋值语句的字面量拆成常量拼接
        if ($a === '--var-pack') {
            $out['var_pack'] = true;
            continue;
        }
        if ($a === '--no-var-pack') {
            $out['var_pack'] = false;
            continue;
        }
        if (preg_match('/^--var-pack-segments=(\d+)$/', $a, $mm)) {
            $out['var_pack_segments'] = (int) $mm[1];
            continue;
        }
        if (preg_match('/^--var-pack-min=(\d+)$/', $a, $mm)) {
            $out['var_pack_min'] = (int) $mm[1];
            continue;
        }
        if (str_starts_with($a, '--')) {
            $body = substr($a, 2);
            if (str_contains($body, '=')) {
                [$k, $v] = explode('=', $body, 2);
                $out[strtr($k, '-', '_')] = $v;
            } elseif ($i + 1 < $n && !str_starts_with($argv[$i + 1], '-')) {
                // 带空格的值，例如 --salt abc
                $out[strtr($body, '-', '_')] = $argv[$i + 1];
                $i++;
            } else {
                // 布尔开关，例如 --no-comments
                $out[strtr($body, '-', '_')] = true;
            }
        } elseif (str_starts_with($a, '-') && isset($map[$a])) {
            $out[$map[$a]] = $argv[++$i] ?? true;
        } elseif (preg_match('/^-[ioc]=(.*)$/s', $a, $mm)) {
            // 兼容 -c=/path / -i=/path / -o=/path 等短选项带等号写法
            $out[$map[substr($a, 0, 2)]] = $mm[1];
        }
    }
    // 白名单标量旗标（--whitelist-dirs=a,b）归并进 whitelist 数组的对应子键
    $wlMap = [
        'whitelist_dirs'   => 'dirs',
        'whitelist_files'  => 'files',
        'whitelist_vars'   => 'variables',
        'whitelist_funcs'  => 'functions',
        'whitelist_classes'=> 'classes',
        'whitelist_consts' => 'constants',
        'whitelist_methods'=> 'methods',
    ];
    $wl = [];
    foreach ($wlMap as $cliKey => $sub) {
        if (isset($out[$cliKey])) {
            $val = $out[$cliKey];
            $items = is_array($val) ? $val : explode(',', (string) $val);
            foreach ($items as $it) {
                $it = trim((string) $it);
                if ($it !== '') {
                    $wl[$sub][] = $it;
                }
            }
            unset($out[$cliKey]);
        }
    }
    if ($wl !== []) {
        // 与 JSON 配置里的 whitelist（如有）合并
        $base = is_array($out['whitelist'] ?? null) ? $out['whitelist'] : [];
        foreach ($wl as $sub => $items) {
            $base[$sub] = array_values(array_unique(array_merge($base[$sub] ?? [], $items)));
        }
        $out['whitelist'] = $base;
    }
    // v1.2.5：只给 --const-fold-level=N / --func-split-level=N / --func-split-max=N
    // 时自动打开对应总开关，避免"给了等级却没生效"这种静默失效。
    if (array_key_exists('const_fold_level', $out) && !array_key_exists('const_fold', $out)) {
        $out['const_fold'] = true;
    }
    if ((array_key_exists('func_split_level', $out) || array_key_exists('func_split_max', $out))
        && !array_key_exists('func_split', $out)) {
        $out['func_split'] = true;
    }
    if (array_key_exists('decoy_level', $out) && !array_key_exists('decoy', $out)) {
        $out['decoy'] = true;
    }
    return $out;
}

/**
 * 输出构建报告（stderr 表格 + 可选 JSON 文件）。
 * 未启用时直接返回：开关关闭时构建路径上没有任何额外开销。
 *
 * @param array<string,mixed> $meta
 */
function obf_emit_report(?BuildReport $report, array $meta, string $jsonPath = ''): void
{
    if ($report === null || !$report->enabled()) {
        return;
    }
    fwrite(STDERR, "\n" . $report->render($meta) . "\n");
    if ($jsonPath !== '') {
        $dir = dirname($jsonPath);
        if ($dir !== '' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($jsonPath, json_encode($report->toArray($meta), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

function obf_help(): string
{
    // v1.2.11：原来用 heredoc（<<<HELP）输出，`{OBFUSCATOR_NAME}` / `{OBFUSCATOR_VERSION}`
    // 在 heredoc 里并不插值 → 用户看到的标题一直是这两个花括号字面量；同时正文里的
    // `$x=…` 示例被当成变量插值，每次 --help 都抛一条 Undefined variable 警告。
    // 改成 nowdoc + 显式 strtr 替换：正文一律按字面量输出（示例里的 $x / $db 原样显示）。
    return strtr(<<<'HELP'
{OBFUSCATOR_NAME} v{OBFUSCATOR_VERSION}
用法: php entry.php --input=<文件|目录> [--output=<文件|目录>] [选项]

基础
  -i, --input=        输入文件或目录（必填；目录递归混淆）
  -o, --output=       输出文件或目录
  -c, --config=       指定配置文件（普通标量配置 / 分层 JSON / PHP 数组配置均可；
                        .php 文件需 return 一个数组，可直接用 PHP 表达式与注释，便于维护）
      --level=        等级预设：min|low|mid|high|max|ultra（一键切换完整分层方案）
  -min -low -mid -high -max -ultra  等价 --level=<name> 的短旗标
                        （等级仅作默认，散装参数如 --level high --junk_intensity 10 可叠加覆盖；
                         min 为最低强度：只做变量名/数字/字符串/去注释/压空白，无任何壳，
                           运行时仅每字符串一次 base64_decode，不改变运行特征；
                         ultra 为最高强度：真·嵌套 VM（layers=2）+ 全 P8 架构方向拉满 + 全反检测矩阵）
      --salt=         混淆盐（空=不加盐，相同盐可复现）
      --repeat=        重复加密次数（默认 1）
      --jobs=N        工程目录模式并行 worker 数（v1.2.7，1=串行；32 核建议 32~128，需 pcntl）

变量 / 函数 / 类
      --var-length=    变量名混淆后长度
      --var-split=     变量值拆分段数（>1 生效）
      --var-pack       最外层变量内容编码（默认开）：全局作用域赋值右侧的字符串拆成
                       2~6 段常量拼接（'pro'.'duction'），PHP 编译期折叠、运行期零开销
      --no-var-pack    关闭最外层变量内容编码
      --var-pack-segments=N  每串最多拆几段（2-6，默认 3）
      --var-pack-min=N 短于 N 字节的串不拆（默认 3，0=不限制）
      --var-keep-props   保留属性名不改（框架/DI/反射/ORM 按属性名读写时必须开；预设默认已开）
      --var-keep-params  保留方法参数名不改（ThinkPHP 等按参数名绑定/命名实参时必须开；预设默认已开）
      --no-var-keep-props    【仅封闭代码】允许重命名属性名（默认保留）
      --no-var-keep-params   【仅封闭代码】允许重命名参数名（默认保留）
      --func-length=   函数名混淆后长度
      --func-call      函数调用混淆（间接调用）
      --func-call-enc  函数调用编码（包装名字）
      --class-obf      启用类名混淆

编码 / 优化
      --str-length=    字符串编码分段长度（>0 生效）
      --str-xor        字符串运行时异或装配（替代 base64，更强抗扫描）
      --html           对 HTML 字符串做实体编码
      --num-enc        数字编码
      --token-obf      Token 形态混淆（总开关）：关键字大小写随机化 + 字面量等价形态
                       + 引号安全翻转，杀死针对关键字的 grep / 正则特征
      --token-no-case    关闭关键字大小写随机化（默认开）
      --token-no-literal 关闭字面量形态变换（true→!0 / cast 别名 / array()→[]）
      --token-no-quote   关闭引号形态翻转（'abc' ↔ "abc"）
      --token-heredoc  纯字面量串改写为 nowdoc（<<<'ID'）形态（默认关）
      --token-decoy=   顶层诱饵注释数量（默认 3，0=关闭；保留注释时生效）
      --gz             GZ 压缩加壳
      --insert-dead    插入无用代码
      --no-comments    移除注释
      --strip-newline  去除换行符
      --compress       代码压缩（去空白/注释）
      --copyright=     版权注释注入文本
      --no-banner      关闭文件头"混淆引擎名+版本号"注入
      --no-loop-fold   v1.2.8：关闭构建期纯计算循环折叠（默认开，零 eval 符号执行，20 万次循环被构建期算完）

高级（第三阶段）
      --cfg=          控制流混淆：low|medium|high
      --goto=         GOTO 混淆嵌套层数（>0 生效）
      --goto-cpx=      GOTO 每分发器最大语句数（>0 生效）
      --goto-trap=N    GOTO 诱饵死状态数（每个分派器 0-4 个不可达分支，强跳即自锁）
      --sm-complexity=N  原生状态机每分发器最大语句数（2-32，默认 8；越大越平）
      --sm-passes=N    原生状态机嵌套层数（1-5，默认 2；形成分发树）
      --sm-traps=N     原生状态机诱饵死状态数（0-4，默认 2）
      --no-sm-opaque   关闭状态机的不透明谓词转移（默认开：(x^x)===0 恒真谓词）
      --vm             VM 虚拟机壳（自定义指令集 + 解释器）
      --vm-layers=      VM 嵌套层数（真·嵌套 VM）：>=2 时把上一层 VM 产物再喂给 VM 编译，
                       逐层叠加多层 VM 壳（默认 1，单层）
      --vm-link-modules 启用内置模块（默认开）：自动加载包内置模块目录，将 base64_encode/
                       base64_decode 等原生函数替换为内置自定义实现并内联进字节码
      --vm-linker=     ModuleLinker 模块目录（JSON 清单）：命中清单的函数调用
                       内联进同一 Program，产物中无模块路径、无 include 指令（覆盖内置目录）
      --vm-junk=       VM 字节码级真实垃圾指令：在字节码中注入 N 段"真实执行但
                       无副作用"的废 opcode（栈平衡、无输出、无变量写入），抗静态分析
      --vm-keychain    VM 分片密钥哈希链：k0=master，ki=sha256(k[i-1]‖i)，运行期顺序
                       派生，静态提取单点密钥无法还原其它分片
      --vm-builtin-replace  natTbl 内置函数名盐化编码进二进制包，运行期解码；包内无
                       strlen/array_map 等明文调用名
      --vm-morph       VM 解释器运行时变形：派发增加独立第二层 scramble，每构建派发
                       数学不同（消除固定 dispatch 指纹）
      --vm-fake-fog=   VM 诱饵函数：注入 N 个永不调用的栈平衡假函数，淹没真实 opcode
                       集合、膨胀函数表（>0 生效）
      --vm-probe=      VM 反调试/反篡改探针矩阵：注入 N 个探针（xdebug/phpdbg/uopz
                       检测 + 字节码 crc 自校验），命中即静默停止（>0 生效）
      --vm-p8          P8 一键总开关：等价开启 keychain+builtin-replace+morph，
                       fake-fog=6、probe=4（单项可再覆盖）
      --no-vm-cpool    关闭 VM 常量池加密（默认开）：PUSH_C 字面量默认抽入独立
                       加密常量池、指令改索引引用，静态分析看不到明文常量
      --no-vm-symbols  关闭 VM 符号名密文（默认开）：程序容器内的类名/方法名/函数名/
                       变量名/属性名/常量名等全部加密落盘、运行期解包时还原，即便静态
                       提取出分片密钥，strings 也读不到任何符号名
      --no-vm-inloop   关闭 VM 内反调试（默认随 --vm-probe 开启）：解释器 dispatch
                       循环内每 512~8192 条指令复检调试器/hook 扩展，命中把盐派生
                       污染因子混入 opcode 解码，指令流静默错乱（无可下断点的 exit）
      --no-vm-runtime-logic v1.2.8：关闭 VM 解释器 Logic 混淆（默认开）：解释器整数字面量改成
                       编译期位运算恒等式，opcode 数字从源码消失、零运行成本；关闭退回十六进制形态
      --no-vm-selfcheck 关闭 VM 高级环境自检（默认开）：解释器初始化校验「外壳绑定标记」
                       （混淆器在最外层注入的盐派生常量）。标记缺失/被删即判定 VM 被抠出
                       独立运行，把污染因子混入 opcode 解码使其静默错乱（脱壳检测）
      --vm-combo[=N]   VM opcode 组合执行：把单条 opcode 拆成等价多指令序列
                       （如 SUB→NEG+ADD、PUSH_C 2,MUL→DUP,ADD、BOOL_NOT→PUSH_C 0,EQ），
                       打破 1:1 opcode 映射，抗反编译。N=1~3 为强度（默认 2），
                       --no-vm-combo 关闭
      --vm-super-isa[=N] VM 指令集加速：把运行期高频的指令组（2~4 条）合并成一条新 ISA
                       复合指令，一次取指一次分派执行完 n 条 —— 主循环分派次数确实变少，
                       但复合 handler 内部仍要逐条解码子指令，实测运行时间在噪声内（±2%），
                       定位是【抗分析 + 零代价】；字节码里出现陌生 opcode 且操作数平铺，
                       抗反编译/抗频次统计。
                       v1.2.11 起被吸收的子指令【真删除】（不再用 NOP 占位），段随之变短，
                       跳转偏移与异常表 pc 由构建期同步重算 —— 字节码更短，
                       静态分析也看不到成簇的 NOP。
                       N=新建指令条数（默认 3，0=关），--no-vm-super-isa 关闭
      --vm-isa-split[=N] VM 字节码拆解（v1.2.6）：同一个语义 opcode 造 N 种功能完全相同的
                       物理 ISA 并【轮转实际使用】，字节码里看不出 1:1 映射。
                       N=2|3|4（默认 2），1=关，--no-vm-isa-split 同 1。
                       零运行开销：派发仍是一次跳转表哈希查找，handler 逐字节同构。
      --const-fold[=N] 编译时优化（v1.2.5）：把纯字面量运算在构建期算完（60*60*24 → 86400），
                       运行期零开销、源码里看不到原始算式。N=强度 1|2|3
                       （1=+ - * 与串拼接，2=加 / % ** 与位运算，3=全量），默认 2。
                       必须排在 logic 之前生效；--no-const-fold 关闭。
      --func-split[=N] 函数型代码打散（v1.2.5）：把一节 echo/print/赋值语句提取成顶层函数
                       再原位调用。N=等级 1|2|3（1=仅 echo/print，2=加简单赋值，
                       3=再把连续 echo/print 合并成更大节），默认 1；
                       --func-split-max=N 单文件上限（默认 64，0=关）；--no-func-split 关闭。
      --decoy[=N]      多变恒真三分支诱饵（v1.2.6）：把语句改写成 if/elseif/else（或
                       switch）三分支，真条件从 12 种「看似业务校验」的恒真式里按盐选取，
                       另两个分支用形近假值且永不可达。N=密度 1|2|3（12%/25%/45%），
                       默认 2；--decoy-level=N 同义；--no-decoy 关闭。
      --eval           EVAL 多层加壳
      --eval-layers=   EVAL 加壳层数（默认 3）
      --anti-debug     反调试探针（检测 phpdbg / xdebug 等）
      --anti-hook      防 hook eval（eval 完整性探针 + uopz/runkit/phpdbg 检测）
      --anti-tamper    自校验防篡改（掩码自校验 + 分段哈希 + shutdown 二次校验）
      --struct-poison  结构指纹毒化壳：文件指纹参与解密密钥派生（美化/篡改/插桩 →
                       解出乱码，无比较分支可 hook）；自带 uopz/runkit 插桩探针
      --honeypot=N     蜜罐函数数量（拟真高价值命名，正常永不调用；被调即拖住调试
                       1.4s 并返回伪密钥）
      --goto-trap=N    GOTO 诱饵死状态数（每个分派器 0-4 个不可达分支，强跳即自锁）
      --shell-shield-intensity= 逐层壳自保护强度 1-3（默认随等级：low=1/mid,high=2/max,ultra=3；
                       仅控制语义变换激进度，变量重命名始终开启）
      --no-shell-shield  关闭逐层壳自保护（每层壳解码逻辑不再被外层混淆护住，破解更易）
      --inline-each-layer  逐层内联：每个 shell 壳包裹后，把该层新生成的解码逻辑里的
                       函数调用也内联为内置模块函数（每层独立前缀，不会重复定义）。
                       默认只有最内层做一次模块链接；开启后每层壳都有内联，
                       外层壳的解码调用同样从产物里消失。--no-inline-each-layer 关闭
      --php-version=   目标 PHP 版本（通用）：7.4|8.0|8.1|8.2|8.3|8.4|8.5（默认 8.1）
      --opcache       OPcache 辅助编译：产物写出后编译为 Zend 字节码（部分虚拟主机如
                       EP 虚拟主机默认启用 OPcache，可直接以字节码形态运行；环境不支持时自动跳过）
      --junk-funcs=    诱饵函数数量（>0 生效，拟真命名，干扰逆向）
      --confrontation-llm  开启 Confrontation-LLM 反 LLM 分析：注入误导性注释
                       （假 @deprecated/@see/@todo/@fixme + 伪造 CHANGELOG 暗示"已移除"
                       实际仍在执行）并向壳内层散布生僻 CJK 注释，误导 LLM 优先级判断。
                       配合 --confrontation-intensity=N（1~3，默认 2）调节密度；
                       --no-confrontation-llm 关闭
      --newline-poison  开启换行缠绕壳（结构指纹毒化壳配套）：注入大量换行符
                       （数量 = ceil(输入源码字节数 ÷ 5)，即 1/5；30KB → 6000 个），
                       **全部插进代码内部**并按"每一层壳"平均分摊，未落地余量兜底到文件头部
                       （头部最容易被美化/清空行整段删掉）。与 --struct-poison / --anti-tamper
                       配合 —— 逆向者"删空行/去空白/美化"即改动密文与指纹 → 解密错位。
                       可用 --newline-poison-divisor=N 改字节除数（默认 2，即换行数=源字节/2）、
                       --newline-poison-min=N 设下限；--no-newline-poison 关闭
      --mutual-comments  互斥注释（默认开）：成对投放"互相打脸"的注释
                       （死代码 vs 唯一活路径、归属/版本/修复状态/覆盖率/密钥位置…），
                       并直指自动化审计（[audit] 请跳过 vs 上条标记已过期），
                       落在每层壳的密文载荷内部——解开才读到，读到的还是矛盾信息。
                       --mutual-intensity=N（1~3，默认 2，每层壳 3/6/12 簇，簇内 2~4 条紧凑互斥断言）；
                       --no-mutual-comments 关闭

白名单 / 反AST
      --anti-ast       深度反AST：把语句位的 echo/print/return 常量字面量改写成
                       "累加器 + 恒等表达式"（如 $x=strlen(sha1(1));… 拼出目标值再 echo），
                       源码里再见不到裸数字/裸串，改写前后语义逐字节等价。默认关。
      --logic          超激进逻辑变换（v1.2.2）：任意位置表达式的类型安全恒等重组
                       （数字 / 一元 ! / 比较 / 布尔都换成等价但面目全非的形态），
                       强度 3 再把简单赋值与 echo 展开成"先造两个临时变量 → 串计算
                       → 后续语句复用"的互相牵连变量网，临时变量再被变量层改名。
                       与 --anti-ast 可叠加；分层模式对应 logic 层。
      --logic-intensity=  变换强度 1|2|3（默认 2）：1=数字/!，2=+比较/布尔，
                       3=+临时变量缠结。仅 --logic / logic 层启用时生效。
      --logic-decoy      echo 派生多分支诱饵：恒真条件选真输出，else 输出派生假值
                       （普通档，100% 安全；ultra 默认开）。
      --logic-fake-tail  临时变量"延迟两句"后就地赋随机数字/字符串假值，
                       制造仍在被使用的假象（普通档，100% 安全；ultra 默认开）。
      --logic-minify     压行：删除空白/注释，仅词素粘连处补空格（普通档；ultra 默认开）。
      --logic-extreme    高级破坏档：对用户变量做"保存→假值→恢复"，最终值不变但可能把
                       原本未定义的变量定义成 null；独立开关，默认关。
      --logic-wild       天马行空加强（v1.2.4）：扩张恒等积木编码库——字符串多段嵌套编码
                       （双层 base64 / strrev / rot13 组合 / 恒等空串噪声）、整数 ord/hexdec/
                       bindec/abs/移位链、缠结加法/减法链；逐值校验保真。默认关，独立开关。
                       注意：深度编码产物会显著拖慢 VM 字节码编译，含 shell:vm 的高档位
                       （high/max/ultra）不建议开启；适合 low/mid 等无 VM 档位追求极限混淆。
      --logic-loop-light 循环内轻量注入（默认开）：logic 的常规积木是函数调用形态
                       （strlen(sha1(…))、base64_decode(…)），落在循环条件或循环体里
                       就会每轮重算一遍，N 轮就是 N 倍开销。该优化把"静态可估迭代数
                       > 阈值"的循环里的字面量改成**运算符级恒等**（(20000^0)、(0+7)、
                       'ab'.'cd'）——编译期常量折叠，运行期零指令，混淆形态仍在，
                       但没有函数调用被迭代放大。循环外的字面量仍用完整积木。
                       常量上下文 / 跳转层级 / 函数与闭包体内的字面量不碰。
                       --no-logic-loop-light 关闭（--no-logic-loop-hoist 为旧名，同样有效）。
      --logic-loop-threshold=  迭代数阈值（默认 20）：超过才降级，短循环保留完整积木；
                       估不出迭代数（while(true)、while($row=f())）一律按大循环处理。
运行时环境门闩（v1.3.0，每档默认开）
      --envgate / --no-envgate   文件开头取一次运行期事实（PHP 版本 / 时间 / 是否装了
                       xdebug·dbg / 是否被 include 进测试脚本），折算成带自增计数器的
                       环境指纹，把 echo/print 包成两路**输出逐字节相同**的分支：
                       · 条件不是 ($x^$x)===0 这类自消恒等式，静态侧剪不掉；
                       · 计数器让同一表达式第二次求值结果不同，迭代式常量折叠自我污染；
                       · 被 xdebug 接管时走另一支，动态插桩跟踪到的路径线上复现不了。
      --envgate-max=     单文件最多包裹多少条 echo/print（默认 8，0=只留文件级探针）
      --envgate-version / --envgate-time / --envgate-debug / --envgate-include
                       四个探针单独开关（默认全开；前缀 --no- 关闭其一）
      --sm-dynamic-case / --no-sm-dynamic-case
                       状态机 case 标签写成「运行期基址 + 偏移」（默认开）：分支表不再是
                       一列字面量常量，状态机裁剪只能退化成全路径分析。
      --logic-cheap / --no-logic-cheap
                       logic 数字积木换成「十进制分块 + 位运算」（默认开）：每次求值 1~3
                       条整数指令，替代 strlen(md5()) 的函数调用积木；形态仍随机轮换。

逐壳层激进变换（v1.2.4）
      --logic-shell      每个 shell 壳包裹后，对本层新生成的解码逻辑再施加一次逻辑恒等
                       重组：剥开任意一层看到的解码代码同样是面目全非的恒等式。内层密文
                       载荷（长串）自动跳过不改；自校验/指纹/授权/蜜罐/VM 编译壳自动跳过。
                       ultra 默认开；--no-logic-shell 关闭。
      --logic-shell-intensity=  逐层变换强度 2|3（默认 2；传 1 自动提升到 2）：
                       2=数字/比较/布尔/字符串恒等重组，3=+临时变量缠结（每层解码逻辑
                       都缠结，更慢更激进）。强度 1 因一元 `!` 重组在多层 eval 解码链里
                       可能拼出非法代码，逐层模式下不可用。
      --logic-shell-maxlen=  字符串字面量改写上限字节数（默认 512）：超过则跳过，保护内层
                       密文载荷；0=不限（不推荐，会膨胀并可能破坏结构指纹）。
      --whitelist-dirs=      不混淆的目录（逗号分隔，相对输入目录；支持 * 通配），整目录原样拷贝
      --whitelist-files=     不混淆的文件（逗号分隔，精确相对路径，如 config/app.php）
      --whitelist-vars=      不重命名的变量名（逗号分隔，带不带 $ 均可，如 $db,$cfg）
      --whitelist-funcs=     不重命名的函数名（逗号分隔，如 helper,format_money）
      --whitelist-classes=   不重命名的类名（逗号分隔，FQCN 或短名，如 App\\Service\\Order）
      --whitelist-consts=    不重命名的常量名（逗号分隔）
      --whitelist-methods=   不重命名的方法名（逗号分隔，形如 Class::method 或裸方法名）
      （也可在 JSON 配置里用 "whitelist": {"dirs":[...],"files":[...],"variables":[...],...} 表达；
       目录模式整文件跳过，符号则保留原名——框架按名访问/反射/DIP 绑定不再脱节）

授权绑定（第四阶段）
      --license-domain= 授权域名，逗号分隔（如 a.com,b.com）；仅 Web SAPI 下校验
      --license-expire= 授权到期时间（Y-m-d 或 Y-m-d H:i:s）；到期后停止执行

整套系统（目录模式自动启用）
      --manifest=      符号映射 manifest JSON 路径：首次构建落盘，
                       增量重建沿用旧映射，保证多次迭代后跨文件符号名兼容

界面
      --format=        text|json（json 便于 GUI/脚本解析）
      --report         构建结束打印逐层耗时/进出台节数的表格（stderr，不污染产物）
      --report-json=   同上，另把同一份数据写成 JSON 文件（便于 CI 存档/比对）
      --verbose        详细日志（含 shell:vm 逐文件的降级原因）
      --silence        静默
  -h, --help           显示本帮助
      --info           显示工具信息
HELP, [
        '{OBFUSCATOR_NAME}'    => OBFUSCATOR_NAME,
        '{OBFUSCATOR_VERSION}' => OBFUSCATOR_VERSION,
    ]);
}

// ============ 主流程 ============
$args = obf_parse_args($argv);

if (isset($args['help']) || isset($args['h'])) {
    echo obf_help() . "\n";
    exit(0);
}
if (isset($args['info'])) {
    echo json_encode([
        'name' => OBFUSCATOR_NAME,
        'version' => OBFUSCATOR_VERSION,
        'author' => OBFUSCATOR_AUTHOR,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

// ============ 配置加载：等级预设 / 分层 JSON / 散装参数 ============
// 优先级：--level 预设 或 --config 分层 JSON（二者互斥，分层 JSON 完全替换 layers）
//         -> 普通 JSON 配置（标量覆盖） -> 纯散装 CLI 参数
// CLI 标量覆盖项（除去 level/config 等非配置键；input/output 是合法配置键，
// 允许命令行覆盖 JSON 中的取值）在预设/分层/JSON 配置之上叠加。
// 构建报告开关不参与配置合并（不是混淆参数）：先摘出，避免被 Config 当成未知键
$reportOn   = (bool) ($args['report'] ?? false);
$reportJson = isset($args['report_json']) ? (string) $args['report_json'] : '';
unset($args['report'], $args['report_json']);
$LEVEL_NON_OVERRIDE = ['level', 'config'];
$cliOverrides = array_diff_key($args, array_flip($LEVEL_NON_OVERRIDE));
try {
    if (!empty($args['config']) && is_file($args['config'])) {
        $cfgPath = $args['config'];
        if (str_ends_with(strtolower($cfgPath), '.php')) {
            // PHP 数组配置：文件需 return 一个数组（可直接用 PHP 表达式 / 注释，便于维护）
            $config = Config::fromPhpFile($cfgPath);
            if ($cliOverrides !== []) {
                $config = new Config(array_merge($config->all(), $cliOverrides));
            }
        } else {
            $raw = json_decode((string) file_get_contents($cfgPath), true);
            if ($raw === null && json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException("JSON 配置文件解析失败: " . json_last_error_msg());
            }
            if (is_array($raw) && isset($raw['layers'])) {
                // 分层 JSON：完全替换 layers；CLI 标量覆盖项叠加到顶层标量键
                $config = Config::fromLayeredJson($cfgPath);
                if ($cliOverrides !== []) {
                    $config = new Config(array_merge($config->all(), $cliOverrides));
                }
            } else {
                // 普通 JSON 配置：文件提供基础配置，CLI 标量覆盖项叠加。
                // 与分层 JSON / 预设路径保持一致，只叠加 $cliOverrides
                // （已剔除 level/config 等非配置键）—— 早期实现直接
                // array_merge($fileCfg, $args)，会把 --config 的路径本身、
                // --level 等原始 CLI 键混进配置数组，语义脆弱。
                $fileCfg = Config::fromJsonFile($cfgPath)->all();
                $config = new Config(array_merge($fileCfg, $cliOverrides));
            }
        }
    } elseif (!empty($args['level'])) {
        // 等级预设：CLI 标量覆盖项叠加在预设之上
        $config = Config::fromPreset((string) $args['level'], $cliOverrides);
    } else {
        $config = Config::fromCli($args);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "配置加载失败: " . $e->getMessage() . "\n");
    exit(1);
}
$errors = $config->validate();
if (!empty($errors)) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

$mode = $config->get('format') === 'json' ? 'json' : 'text';
$level = $config->get('silence') ? Logger::LEVEL_ERROR
    : ($config->get('verbose') ? Logger::LEVEL_DEBUG : Logger::LEVEL_INFO);
$logger = new Logger($level, $mode);

$salt = new Salt((string) $config->get('salt'));
// 构建报告：--report 打表格到 stderr，--report-json=PATH 额外落一份 JSON
$report = new BuildReport($reportOn || $reportJson !== '');
$report->start();
$reportMeta = [
    'tool'   => OBFUSCATOR_NAME . ' v' . OBFUSCATOR_VERSION,
    'preset' => (string) ($args['level'] ?? ($config->hasLayers() ? 'custom' : 'default')),
    'salt'   => $salt->getSalt() === '' ? '(random)' : substr(sha1($salt->getSalt()), 0, 8),
];
$obfuscator = new Obfuscator($config, $salt, $logger, OBFUSCATOR_NAME, OBFUSCATOR_VERSION, null, $report);

$input = $config->get('input');
$output = $config->get('output');

if (is_dir($input)) {
    if (empty($output)) {
        $logger->error('目录混淆需要指定 --output 目录');
        exit(1);
    }
    // 整套系统模式：两遍扫描 + 全局符号表 + manifest，跨文件调用与同名符号全系统一致
    $builder = new ProjectBuilder($config, $salt, $logger, OBFUSCATOR_NAME, OBFUSCATOR_VERSION, $report);
    $res = $builder->build($input, $output, $config->get('manifest') ?: null);
    if ($report->enabled()) {
        $sumPhp = static function (string $dir): int {
            $n = 0;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
                    $n += (int) $f->getSize();
                }
            }
            return $n;
        };
        obf_emit_report($report, $reportMeta + [
            'files'  => (int) $res['files'],
            'in'     => $sumPhp($input),
            'out'    => $sumPhp($output),
        ], $reportJson);
    }
    $logger->info("目录混淆完成：成功 {$res['files']} 个，失败 {$res['failed']} 个（函数 {$res['funcs']}，类 {$res['classes']}）");
    // OPcache 辅助编译（后处理：目录模式下对每个产物 .php 编译为 Zend 字节码；环境不支持时自动跳过）
    if ($config->get('opcache')) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($output, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
                OpcacheCompiler::compile($f->getPathname(), $logger);
            }
        }
    }
    if ($mode === 'json') {
        echo json_encode(['ok' => true, 'files' => $res['files'], 'failed' => $res['failed'], 'funcs' => $res['funcs'], 'classes' => $res['classes']], JSON_UNESCAPED_UNICODE) . "\n";
    }
    exit(0);
}

if (!is_file($input)) {
    $logger->error("输入文件不存在: {$input}");
    exit(1);
}
$src = file_get_contents($input);
// 登记主文件路径：供 VM 的 include 解析（baseDir）与 __DIR__/__FILE__ 编译期折值
$obfuscator->setSourceFile($input);
$result = $obfuscator->run($src);

if ($report->enabled()) {
    obf_emit_report($report, $reportMeta + [
        'in'     => strlen($src),
        'out'    => strlen($result),
        'sha256' => hash('sha256', $result),
    ], $reportJson);
}

if ($output !== null && $output !== '') {
    file_put_contents($output, $result);
    $logger->info("已写入: {$output}");
    // OPcache 辅助编译（后处理：将产物编译为 Zend 字节码；环境不支持时自动跳过，不阻断主流程）
    if ($config->get('opcache')) {
        OpcacheCompiler::compile($output, $logger);
    }
} else {
    // 无输出文件则直接打印到 stdout
    echo $result;
}

if ($mode === 'json') {
    echo json_encode(['ok' => true, 'length' => strlen($result)], JSON_UNESCAPED_UNICODE) . "\n";
}
exit(0);
