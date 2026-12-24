<?php
/**
 * 混淆调度器（Obfuscator）
 *
 * 按配置顺序编排各混淆模块，支持重复加密（--repeat）。
 *
 * 内部单次管线（token 级）：
 *   1. 变量名混淆
 *   2. 函数名混淆（命名）
 *   3. 函数调用混淆（仅最后一次重复执行）
 *   4. 类名混淆
 *   5. 控制流混淆 / GOTO 混淆（仅最后一次重复执行）
 *   6. 数字编码
 *   7. 字符串编码（--str-xor 时改用运行时异或装配）
 *   8. 移除注释
 *   9. 插入无用代码
 *   10. 序列化钩子
 *   11. 空白 / 压缩
 *
 * 重复结束后（字符串级，按序包裹，每步 php -l 校验，失败回滚）：
 *   - 目标 PHP 版本外壳
 *   - 反调试探针
 *   - VM 虚拟机壳 / EVAL 加壳
 *   - GZ 压缩加壳（最终外壳）
 *   - 诱饵函数（整体编码进 gzinflate/base64 壳，不暴露明文，永不调用、零运行期开销）
 *   - 文件头版权注释（须在自校验前，使基线包含该注释）
 *   - 蜜罐函数（钓鱼假函数，落在毒化壳受护区内）
 *   - 结构指纹毒化壳（受护区指纹进密钥派生；美化/篡改/插桩 → 解出乱码）
 *   - 自校验防篡改（守卫逻辑本身编码进 gzinflate/base64 壳，不再明文暴露，且无忙等开销）
 *
 * 最外层：授权绑定守卫（如配置）。文件头"引擎名 + 版本号"注入在毒化壳之内。
 */

declare(strict_types=1);

require_once __DIR__ . '/ShellBinding.php';
require_once __DIR__ . '/Support/InlineHtml.php';

final class Obfuscator
{
    /**
     * 本工具 VM 产物的"构建标记"：追加在产物末尾的短注释。
     *
     * 用途：真·嵌套 VM（vm_layers>=2）时识别"上一层已经是 VM 产物"。这种产物绝不能
     * 再走一遍普通编译——那等于把运行期解释器本身编译成字节码（VM 类语义、$GLOBALS
     * 桥、by-ref 形参数组都没有等价表达），实测会静默挂死。带标记时改走不透明载荷嵌套。
     *
     * 标记本身不含工具指纹，删掉它也不会改变产物语义（只是退化为"重新编译"）。
     */
    private const VM_ARTIFACT_MARK = '/*@vmb:2f9c*/';

    /**
     * 逐层内联必须跳过的「指纹 / 明文锚点敏感层」。
     *
     * structpoison / anti_tamper 在应用时就把文件（或受护区段）的哈希写进自己的
     * 守卫里；license 与 honeypot 依赖固定明文结构；newline_poison 的换行配额也
     * 已按层算好。若在这些层之后再改写函数名，运行期自校验必然失配
     * （AntiTamper 报 "fatal: cannot continue"、StructPoison 解出乱码）。
     * 这些层都在编码壳之外/末尾，跳过内联不影响「每个编码壳都有内联」的目标。
     *
     * shell:vm 同样跳过：VM 产物是解释器代码，其内建调用（call_user_func 等）对
     * 名称/回调语义敏感，改用模块函数会触发 TypeError；且 VM 内部已有自己的
     * 字节码级模块链接（ModuleLinker 内联进 Program），不缺这层原生内联。
     */
    private const INLINE_SKIP_LAYERS = [
        'shell:vm'             => true,
        // VM 层之前的最内层守卫：这里内联出来的自定义函数名会被 VM 编译器当成
        // CALL_NATIVE，运行期 call_user_func 找不到（low/mid 无 VM 故不暴露）。
        'shell:anti_debug'     => true,
        'shell:anti_hook'      => true,
        // 反剥离互锁壳：define/constant/defined 的锚点名是字符串常量，内联会改写解码器里的
        // base64_decode/gzinflate 调用并追加函数定义，干扰「锚点就位」的精确判定；跳过内联。
        'shell:anti_strip'     => true,
        'shell:structpoison'   => true,
        'shell:anti_tamper'    => true,
        'shell:license'        => true,
        'shell:honeypot'       => true,
        'shell:newline_poison' => true,
    ];

    /**
     * v1.2.4 逐壳层激进变换（logic_shell）必须跳过的层。
     *
     * 逻辑变换作用于「该层包裹后的整段代码」，因此有两类层不能参与：
     *   1) 自校验 / 指纹 / 明文锚点 / 换行配额敏感层 —— 这些层在 applyShellLayer() 时
     *      刚把哈希写进守卫、把锚点写成固定明文、把换行按配额插好，之后再对整段
     *      代码做 token 级恒等重组会改变字节，导致运行期自校验失配 / 锚点找不到 /
     *      换行配额被破坏（与 INLINE_SKIP_LAYERS / shieldIfNeeded 同理）。
     *   2) VM 编译壳 —— 解释器代码里 opcode 常量/数组索引是密集数字，逻辑变换会
     *      把它们改写成 strlen(md5()) 积木，令每条指令分派都付出函数调用代价
     *      （运行期性能灾难）；且 VM 产物本身是自定义 ISA 字节码，属"编译壳"而非
     *      "解码壳"，它在外层 eval/gz 包裹时其解码逻辑会被逐层变换间接保护。
     *
     * 其余解码壳（eval / gz / anti_debug / anti_hook / module_link）逐层施加。
     */
    private const LOGIC_SHELL_SKIP_LAYERS = [
        'shell:vm'             => true,
        'shell:structpoison'   => true,
        'shell:anti_tamper'    => true,
        'shell:license'        => true,
        'shell:honeypot'       => true,
        'shell:newline_poison' => true,
        'shell:anti_strip'     => true,
    ];

    public function __construct(
        private Config $config,
        private Salt $salt,
        private Logger $logger,
        private string $toolName = '嗷呜awaのphp混淆器',
        private string $toolVersion = 'dev',
        private ?SymbolTable $symbols = null,
        private ?BuildReport $report = null
    ) {
        $this->inj = null;
        // v1.1.8：未指定盐时用**随机盐**兜底。整套系统约 20 处以 salt->isEmpty() 分流
        // （有盐走确定性派生、无盐走 random_bytes 兜底），那批 random 分支长期缺乏覆盖，
        // 实测存在约 1/250 的偶发失败。随机盐兜底后：未指定盐时依然「每次构建产物不同」，
        // 但走的全是与指定盐时相同的派生路径，偶发失败随之消失（详见 Salt::random）。
        if ($this->salt->isEmpty()) {
            $this->salt = Salt::random();
        }
    }

    private ?CodeInjector $inj = null;

    /**
     * shell:vm 降级原因的已报告集合（同一原因整站只 warn 一次）。
     *
     * 背景：VM 字节码编译是「按文件」的，某些文件天然不可编译（顶层 enum、带
     * bracketed namespace 块、运行期 case 标签等），会退化成「不透明载荷嵌套」——
     * 源码仍以加密载荷交 VM 的 _PHPRUN 执行，只是不走字节码。整站构建时这种
     * 文件可能成百上千，逐文件 warn 会把构建日志刷爆，反而没人看；按原因去重后
     * 每条原因只出现一次，第一次仍是 warn 级别（不静默），后续降为 debug 详情。
     *
     * @var array<string,bool>
     */
    private array $vmNestSeen = [];

    /** 构建报告收集器（--report 时非空；未启用时各层计时分支整体跳过） */
    public function report(): ?BuildReport
    {
        return $this->report;
    }

    /** 逐层内联的层序号（同 salt 可复现的独立前缀来源） */
    private int $layerLinkSeq = 0;

    /**
     * 原始输入是否含顶层 return（config/provider/service/route 等"return 数组"文件）。
     *
     * v1.2.7 整站 max 结论：分层管线里 shell:anti_debug/anti_hook 守卫会把顶层
     * `return @eval(...)` 与后续 token 层（大小写扰动 / 字符串编码 / 压缩）交织，
     * 使 eval/gz/vm 壳在自己那层输入上用 hasTopLevelReturn() 重新检测时得到假阴性 ——
     * 于是 VM 不跳过（把顶层 return 编进 IIFE 丢掉）、eval/gz 不透传，最终
     * `include config/app.php` 从"返回数组"退化成 int(1)，框架初始化即 TypeError。
     *
     * 修法：在 run()/runLayered() 入口对【原始输入】判定一次并缓存，三个编码壳统一用它：
     *   - shellVmOnce：含顶层 return 的文件跳过 VM（VM 的 IIFE 本就吞顶层 return，早有此规）；
     *   - eval/gz：强制返回值透传（每层以 `return @eval(...)` 收尾，逐层冒泡）。
     * 每次 run 重算，ProjectBuilder 逐文件调用互不污染。
     */
    private bool $srcHasTopReturn = false;

    /**
     * 原始输入是否为带 shebang（`#!/...`）的 CLI 入口脚本。
     *
     * v1.2.7：`#!/usr/bin/env php` 只能出现在文件最开头、由 PHP CLI 解释器跳过；
     * 一旦被 VM 的 PHPRUN / EVAL 壳包进 `eval()`，shebang 与其后的 `<?php` 开标签
     * 会在 eval 内产生裸 `<` token → `unexpected token "<"`。这类文件（如 ThinkPHP
     * 根 `think` 入口）必须跳过 VM 壳，保留 shebang 在文件首行的原生语义。
     */
    private bool $srcHasShebang = false;

    /** v1.2.7：暂存的 shebang 首行（含换行），产物最外层拼回；非 shebang 文件为空串。 */
    private string $shebangPrefix = '';

    /**
     * 登记当前被混淆的主文件路径（供 VM include 解析用）：
     *  - baseDir = dirname(path)：运行期动态 include 的相对路径回退基准
     *  - curFile = path：__DIR__ / __FILE__ 的编译期折值来源（产物是单文件，
     *    运行期自身路径与源无关，必须忠实保义折值为原始源码路径）
     * 多文件场景（ProjectBuilder）每个文件混淆前重新登记即可。
     */
    public function setSourceFile(string $path): void
    {
        $this->srcFile = $path;
    }

    private string $srcFile = '';
    /** 原始源码顶层的静态 require_once/include_once，供 CPV 在类桩之前原生预加载 */
    private string $originalOnceIncludes = '';

    /**
     * 执行完整混淆，返回最终源码字符串（对外入口）。
     *
     * v1.2.7：shebang 文件的 shebang 行在 runInner() 里被剥离暂存，这里统一在产物
     * 最外层拼回，保证 `#!/usr/bin/env php` 仍在文件首行（CLI 解释器依赖它）。
     */
    public function run(string $code): string
    {
        $result = $this->runInner($code);
        if ($this->srcHasShebang && $this->shebangPrefix !== '') {
            return $this->shebangPrefix . $result;
        }
        return $result;
    }

    /**
     * 实际混淆管线（run 的内部实现）。
     *
     * 若配置含分层定义（--level 预设或自定义分层 JSON），走分层执行模型 runLayered()；
     * 否则走旧版顺序管线（保持向后兼容，ProjectBuilder 等调用方不受影响）。
     */
    private function runInner(string $code): string
    {
        // v1.2.7：CLI shebang 行必须在 InlineHtml::normalize 之前【剥离并暂存】——
        // 它只能位于产物文件首行由 PHP CLI 解释器跳过；若留进 $code，后续 VM/EVAL/GZ
        // 编码壳会把 shebang 连同其后的 `<?php` 一起塞进 eval()，在 eval 内 shebang
        // 变成裸 `<` token → unexpected token "<"（ThinkPHP 根 think 入口实测踩坑）。
        // 这里剥掉 shebang，让各层只处理纯 `<?php` 代码，最后在产物最外层拼回。
        $this->srcHasShebang = false;
        $this->shebangPrefix = '';
        if (str_starts_with($code, '#!')) {
            $nl = strpos($code, "\n");
            if ($nl !== false) {
                $this->srcHasShebang = true;
                $this->shebangPrefix = substr($code, 0, $nl + 1); // 含换行，保持与原生一致
                $code = substr($code, $nl + 1);
            }
        }
        // 高级混写：PHP/HTML 交错段先规范化为等价纯 PHP（HTML 段 -> echo 字面量）。
        // 否则 VM / EVAL 壳把整段载荷塞进 eval() 时 HTML 会被当 PHP 解析而 fatal，
        // shell:module_link 追加的内联函数定义也会落进闭合标签之后的 HTML 里破坏语法；
        // 末尾 HTML 的换行还会被 runLayered 的 rtrim 吃掉造成输出差一字节。
        // 纯 PHP 源码（无 T_INLINE_HTML / T_CLOSE_TAG / T_OPEN_TAG_WITH_ECHO）原样返回。
        // v1.2.7：normalize 之前先记录「本文件是 PHP/HTML 混写模板」。这类文件被改写成
        // 一串相邻 `echo '<HTML片段>';` 后，激进的 logic / decoy 变换会在外壳重 token 化时
        // 把其中某些字面量吞掉（实测 `class="sale"`→`sale`、`(奇)`→空白，整站运行非逐字节
        // 一致）。输出模板的这类变换无实质混淆收益，按「宁可不混淆也不可改炸」对混写文件
        // 跳过这两层，保留其余全部混淆强度。
        $hadInlineHtml = InlineHtml::needs($code);
        $code = InlineHtml::normalize($code);
        $this->srcHasTopReturn = TokenScan::hasTopLevelReturn($code);
        // 在控制流平坦化/字符串编码之前捕获原始顶层一次性包含，避免 CPV 真实类桩
        // 因 use Trait / extends 的依赖文件尚未原生 require 而报 Trait/Class not found。
        if (!class_exists(ClassPreservingVm::class, false)) {
            require_once __DIR__ . '/Vm/ClassPreservingVm.php';
        }
        $this->originalOnceIncludes = ClassPreservingVm::extractOriginalOnceIncludes($code);
        if ($this->config->hasLayers()) {
            if ($hadInlineHtml && $this->config->get('mixed_html_skip_aggressive', true)) {
                $layers = $this->config->getLayers();
                $layers = array_values(array_filter($layers, static function (array $l): bool {
                    return !in_array($l['name'] ?? '', ['logic', 'decoy'], true);
                }));
                $this->config->setLayers($layers);
                $this->logger->debug('混写模板：已跳过 logic / decoy 激进变换层（保运行逐字节一致）');
            }
            return $this->runLayered($code);
        }
        // 换行缠绕配额：= 输入源码字节数 / divisor（默认 5），按"每一层壳"平均分摊
        $this->mcActive = true;
        $this->nlInit(
            $this->config->get('newline_poison') ? strlen($code) : 0,
            $this->nlPlanSingle()
        );
        $repeat = max(1, (int) $this->config->get('repeat'));
        $current = $code;
        $lastGood = $code;

        for ($pass = 1; $pass <= $repeat; $pass++) {
            $isLast = $pass === $repeat;
            try {
                $result = $this->pipelineOnce($current, $isLast);
            } catch (Throwable $e) {
                $this->logger->warn("第 {$pass} 次混淆异常，回滚到第 {$pass} 次之前的安全版本：" . $e->getMessage());
                $current = $lastGood;
                break;
            }
            $check = (new Validator($this->logger))->checkSyntaxString($result);
            if (!$check['ok']) {
                $this->logger->warn("第 {$pass} 次混淆产物未通过 php -l，回滚到第 {$pass} 次之前的安全版本");
                $current = $lastGood;
                break;
            }
            $lastGood = $result;
            $current = $result;
        }

        // ===== 字符串级外壳（依次包裹；每步 php -l 校验，失败回滚） =====
        // 说明：每层壳包裹前先注入"本层分内的换行"（poisonTick），使换行散落在每一层壳里，
        // 而不是集中成一段——越内层的换行会被后续壳一并加密进密文，成为载荷的一部分。
        $current = $this->injectTicks($current, 'phpver');
        $phpVer = new PhpVersion($this->logger, $this->salt);
        $phpVer->setTarget((string) $this->config->get('php_version'));
        $current = $this->shell($current, '目标PHP版本外壳', fn ($c) => $phpVer->wrap($c), 'phpver');

        // 外壳绑定 / 脱壳检测：仅当 vm + vm_selfcheck 同时开启时注入（标记定义由外壳层负责，
        // 反调试守卫与 VM 运行期各自独立校验）。该常量仅完整混淆文件携带，VM 被抠出独立运行即失效。
        $this->selfcheck = (bool) $this->config->get('vm_selfcheck') && (bool) $this->config->get('vm');

        // 反调试 / 防 hook eval：置于编码壳之前（最内层），被 vm/eval/gz 裹入密文，
        // 攻击者须先破壳才能看到、更无从"整段删除代码块"让保护蒸发。
        if ($this->config->get('anti_debug')) {
            $adProbes = (string) $this->config->get('ad_probes');
            // 'shell' 探针校验的是「外壳绑定标记」——该标记只在 selfcheck 开启时
            // 才被注入产物。若标记不存在而探针仍在，守卫会永远判定"脱壳"→
            // 产物一运行就 exit(1)。故此处把两者绑定：标记不存在则剔除该组。
            $hasBinding = $this->selfcheck;
            if ($hasBinding) {
                if (strpos($adProbes, 'shell') === false) {
                    $adProbes = $adProbes === '' ? 'shell' : $adProbes . ',shell';
                }
            } else {
                $adProbes = trim(str_replace('shell', '', $adProbes), ',');
                if (trim((string) $this->config->get('ad_probes')) !== '' && strpos((string) $this->config->get('ad_probes'), 'shell') !== false) {
                    $this->logger->warn('反调试：未启用 VM 自检，\'shell\' 探针已剔除（无绑定标记可比对）');
                }
            }
            $adOpts = [
                'probes'    => $adProbes,
                'intensity' => (int) $this->config->get('ad_intensity'),
            ];
            if ($adProbes === '') {
                $this->logger->warn('反调试：无有效探针组，跳过反调试层');
            } else {
                $current = $this->injectTicks($current, 'anti_debug');
                $current = $this->shell($current, '反调试探针', fn ($c) => (new AntiDebug($this->salt, $this->logger))->wrap($c, $adOpts), 'anti_debug');
            }
        }
        if ($this->config->get('anti_hook')) {
            $ahOpts = ['strict' => (bool) $this->config->get('ah_strict')];
            $current = $this->injectTicks($current, 'anti_hook');
            $current = $this->shell($current, '防hook eval守卫', fn ($c) => (new AntiHookEval($this->salt, $this->logger))->wrap($c, $ahOpts)['code'], 'anti_hook');
        }
        if ($this->config->get('vm')) {
            // 新方案：统一走自定义指令集 VM（VmRuntimeGenerator），替代旧版 XOR+eval 壳。
            // 旧 VirtualMachine（XOR+eval）对含类/HTML 的样例覆盖度差、产物运行不一致，已弃用。
            $vmOpts = [
                'flatten'      => (bool) $this->config->get('vm_flatten'),
                'stateMachine' => (bool) $this->config->get('vm_state_machine'),
                'chunks'       => (int) $this->config->get('vm_chunks'),
                // P6: ModuleLinker 模块目录（仅显式配置自定义 vm_linker 时链接字节码模块；
                // 默认内置 PHP 重实现模块在解释执行下极慢，原生名称隐藏由 natTbl 密文承担）
                'moduleDir'    => $this->resolveModuleDir($this->vmBytecodeModuleDir()),
                'junk'         => (int) $this->config->get('vm_junk'),
                // P8: 五个架构方向（默认全关）
                'keychain'       => (bool) $this->config->get('vm_keychain'),
                'builtinReplace' => (bool) $this->config->get('vm_builtin_replace'),
                'morph'          => (bool) $this->config->get('vm_morph'),
                'fakeFog'        => (int) $this->config->get('vm_fake_fog'),
                'probe'          => (int) $this->config->get('vm_probe'),
                // VM 常量池加密（默认开，--no-vm-cpool 关）
                'cpool'          => (bool) $this->config->get('vm_cpool'),
                // v1.2.8：常量池流加密哈希预算（构建/运行端同值）
                // VM 符号密文化（默认开，--no-vm-symbols 关）：程序容器内符号名加密落盘
                'symbols'        => (bool) $this->config->get('vm_symbols'),
                // VM 嵌套层数（真·嵌套 VM）：把上一层产物再喂给 VM 编译，实现多层 VM 壳。
                // 默认 1（单层）；>=2 时逐层回灌自己，每层先剥 PHP 开闭标签。
                'layers'         => max(1, (int) $this->config->get('vm_layers')),
                // VM opcode 组合执行（--vm-combo）：单 opcode 拆等价多指令序列，抗反编译。0=关。
                'combo'          => (int) $this->config->get('vm_combo'),
                // VM 指令集加速（--vm-super-isa）：把高频指令组合并为新 ISA 复合指令。
                // 0=关；默认 3 条。既提速（少走主循环分派）又干扰逆向（出现陌生 opcode）。
                'superIsa'       => max(0, (int) $this->config->get('vm_super_isa')),
                // VM 字节码拆解（--vm-isa-split=N）：同一语义造 N 种等价 ISA 物理码。
                'isaSplit'       => max(1, min(4, (int) $this->config->get('vm_isa_split'))),
                // VM JIT 友好模式（--no-vm-jit 关）：内联编码栈，利于 OPcache JIT 追踪。
                'jit'            => (bool) $this->config->get('vm_jit'),
                'inloop'         => (bool) $this->config->get('vm_inloop'),
                // VM 高级环境自检（脱壳独立执行检测）：仅混淆器显式开启，见 buildArtifact selfcheck 选项。
                'selfcheck'      => $this->selfcheck,
            ];
            $current = $this->injectTicks($current, 'vm');
        $current = $this->shell($current, 'VM虚拟机壳', fn ($c) => $this->shellVm($vmOpts, $c), 'vm');
        } elseif (trim((string) $this->config->get('vm_linker')) !== '') {
            // 散装键模式（无 --level 分层）的原生模块链接：仅在用户【显式】指定
            // --vm-linker 模块目录时启用。切勿用 vm_link_modules（默认 true）作条件——
            // 那会让所有散装键构建（如 --newline-poison）默认内联模块，改变默认产物
            // 形态并削弱换行毒化壳（实测可见换行 701→329，hardening_v108 回归）。
            // 分层档位的启用不经 pipelineOnce：low/mid 由预设的 shell:module_link 层负责，
            // high/max/ultra 由 shell:vm 的字节码内联负责，「low 及以上都开」不受影响。
            $current = $this->injectTicks($current, 'module_link');
            $current = $this->shell($current, '模块链接(原生)', fn ($c) => $this->shellModuleLink([], $c), 'module_link');
        }
        if ($this->config->get('eval')) {
            $current = $this->injectTicks($current, 'eval');
            $current = $this->shell($current, 'EVAL加壳', fn ($c) => (new EvalShell($this->salt, $this->logger))->wrap($c, (int) $this->config->get('eval_layers')), 'eval');
        }
        if ($this->config->get('gz')) {
            $gzOpts = [
                'decoy'  => (bool) $this->config->get('gz_decoy'),
                'chunks' => (int) $this->config->get('gz_chunks'),
            ];
            $current = $this->injectTicks($current, 'gz');
            $current = $this->shell($current, 'GZ压缩加壳', fn ($c) => (new GzEncoder($this->logger, $this->salt))->wrap($c, $gzOpts), 'gz');
        }
        // 外壳绑定标记（脱壳检测）：注入在 gz/eval/vm 全部编码壳【之外】，但仍在 Copyright /
        // 自校验 / 授权守卫等外层之前——既保证标记不被裹进 VM 内层（VM 被抠出独立运行时标记随之
        // 消失、自检判定脱壳并污染指令），又让自校验防篡改的基线哈希覆盖到本标记（避免误报篡改）。
        // 仅 vm+vm_selfcheck 开启时注入。
        if ($this->selfcheck) {
            $current = $this->injectShellBinding($current);
        }
        // 诱饵函数：拟真命名 + 拟真函数体，整体编码进 gzinflate/base64 壳（不暴露明文），
        // 永不调用、零运行期开销；追加在加壳之后、自校验之前，使防篡改基线包含该壳行。
        $junk = (int) $this->config->get('junk_funcs');
        if ($junk > 0) {
            $current = $this->injectTicks($current, 'junk');
            $current = $this->shell($current, '诱饵函数', fn ($c) => (new JunkFunctions($this->salt, $this->logger))->inject($c, $junk), 'junk');
        }

        // 文件头引擎信息：须在自校验前注入，使防篡改基线包含该头注释，
        // 否则运行期 __FILE__ 含头注释而基线不含，会误报"被篡改"。
        $current = (new Copyright($this->logger))->inject($current, $this->config, $this->toolName, $this->toolVersion);

        // Confrontation-LLM：反 LLM 静态分析。须在自校验/毒化壳之前注入（本行位于其内，
        // 使伪造注释与生僻 CJK 一并纳入防篡改指纹），且仅产生纯注释，绝不影响运行。
        if ($this->config->get('confrontation_llm')) {
            if (!class_exists(LlmConfrontation::class, false)) {
                require_once __DIR__ . '/Confrontation/LlmConfrontation.php';
            }
            $current = (new LlmConfrontation($this->salt))->inject($current, (int) $this->config->get('confrontation_intensity'));
        }

        // 防 hook eval 守卫已在编码壳之前（最内层）注入，此处不再单独处理；
        // 其行被 vm/eval/gz 裹入密文，自校验防篡改的分段哈希覆盖的是该密文区段。

        // 蜜罐函数（钓鱼陷阱）：拟真高价值命名，正常永不调用（零影响）；
        // 必须注入在毒化壳【之前】：毒化壳只对自己标记区段做指纹，蜜罐落在区内。
        $hp = (int) $this->config->get('honeypot');
        if ($hp > 0) {
            if (!class_exists(Honeypot::class, false)) {
                require_once __DIR__ . '/ControlFlow/Honeypot.php';
            }
            $current = $this->injectTicks($current, 'honeypot');
            $current = $this->shell($current, '蜜罐函数', fn ($c) => (new Honeypot($this->logger, $this->salt))->inject($c, $hp), 'honeypot');
        }

        // 换行缠绕壳：配额已在前面的每一层壳前按 1/N 分摊注入（poisonTick），
        // 此处补上"换行层自己那一份"，并把它压在毒化壳之前——
        // 使换行随内层代码一同被加密进密文（配合毒化壳：删空白 → 密文/指纹错位）。
        if ($this->config->get('newline_poison')) {
            $current = $this->injectTicks($current, 'newline_poison');
        }

        // 结构指纹毒化壳（真最外层）：指纹对象 = 除自身载荷外的完整最终文件，
        // 文件被美化/篡改 → 密钥错位解出乱码（校验结果进数据流，无分支可绕）。
        if ($this->config->get('struct_poison')) {
            $current = $this->injectTicks($current, 'structpoison');
            if (!class_exists(StructPoison::class, false)) {
                require_once __DIR__ . '/Encode/StructPoison.php';
            }
            $current = $this->shell($current, '结构指纹毒化壳', fn ($c) => (new StructPoison($this->logger, $this->salt))->wrap($c, ['shield' => true, 'intensity' => (int) $this->config->get('shell_shield_intensity')]), 'structpoison');
        }

        // 自校验防篡改置于最外层：掩码自校验 + 分段哈希 + shutdown 二次校验（逻辑全部编码）
        if ($this->config->get('anti_tamper')) {
            $atOpts = [
                'segments' => (int) $this->config->get('at_segments'),
                'shutdown' => (bool) $this->config->get('at_shutdown'),
            ];
            $current = $this->shell($current, '自校验防篡改', fn ($c) => (new AntiTamper($this->salt, $this->logger))->wrap($c, $atOpts, $this->shieldOpts())['code'], 'anti_tamper');
        }

        // 授权绑定守卫（域名 + 有效期）：置于最外层（anti_tamper 之外），未配置时完全不注入
        $dom = (string) $this->config->get('license_domain');
        $exp = (string) $this->config->get('license_expire');
        if ($dom !== '' || $exp !== '') {
            $current = $this->shell($current, '授权绑定守卫', fn ($c) => (new LicenseGuard($this->salt, $this->logger))->wrap($c, $dom, $exp)['code'], 'license');
        }

        return $current;
    }

    // ============================================================
    //  分层执行模型（等级预设 / 自定义分层 JSON）
    // ============================================================

    /**
     * 分层执行：layers 按顺序执行。token 级层累积作用于同一 token 流，
     * shell:* 层包裹源码字符串。每层独立 try/catch + php -l 校验，失败回滚到上一层产物。
     */
    private function runLayered(string $code): string
    {
        foreach ((array) $this->config->get('layer_warnings', []) as $w) {
            $this->logger->warn((string) $w);
        }
        $rawLayers = $this->config->getLayers();
        // --newline-poison 在分层/预设模式下按需注入换行缠绕层：
        // 插在 shell:structpoison 之前（有则紧邻，无则追加）。orderShellLayers 会把它归入
        // preTail，与 honeypot/structpoison 同级——在无 structpoison 的等级（mid/high）里它
        // 落在所有编码壳之后，换行在最终文件中【可见】；在 max/ultra（含 structpoison）里
        // 换行随内层代码被加密进密文（配合毒化壳）。
        if ($this->config->get('newline_poison')) {
            $hasNp = false;
            foreach ($rawLayers as $l) {
                if (($l['name'] ?? '') === 'shell:newline_poison') {
                    $hasNp = true;
                    break;
                }
            }
            if (!$hasNp) {
                $npLayer = [
                    'name'   => 'shell:newline_poison',
                    'params' => [
                        'divisor'      => (int) $this->config->get('newline_poison_divisor'),
                        'min'          => (int) $this->config->get('newline_poison_min'),
                        'string_ratio' => 0.4,
                    ],
                    'inject' => [],
                ];
                $at = null;
                foreach ($rawLayers as $i => $l) {
                    if (($l['name'] ?? '') === 'shell:structpoison') {
                        $at = $i;
                        break;
                    }
                }
                if ($at === null) {
                    $rawLayers[] = $npLayer;
                } else {
                    array_splice($rawLayers, $at, 0, [$npLayer]);
                }
            }
        }
        $layers = $this->orderShellLayers($rawLayers);
        // 外壳绑定 / 脱壳检测：分层模式下 VM 由 shell:vm 层启用（vm 配置键未必为真），
        // 故以"是否存在 shell:vm 层"判定是否启用；与 vm_selfcheck 配置共同决定。
        $hasVmLayer = false;
        foreach ($rawLayers as $l) {
            if (($l['name'] ?? '') === 'shell:vm') {
                $hasVmLayer = true;
                break;
            }
        }
        $this->selfcheck = (bool) $this->config->get('vm_selfcheck') && $hasVmLayer;
        // 换行缠绕配额：输入源码字节数 / divisor，按"每一层壳"平均分摊（见 poisonTick）
        $this->mcActive = true;
        $this->nlInit(
            $this->config->get('newline_poison') ? strlen($code) : 0,
            $this->nlPlanLayered($layers)
        );
        $current = rtrim($code);
        $tokens = null; // 连续 token 层累积于此，遇 shell 层再 emit
        $bindingInjected = false;

        // 文件头 banner 必须位于【毒化壳之内】：毒化壳的指纹对象是除载荷外的完整最终
        // 文件，若 banner 在壳之后追加，构建期骨架与运行期 __FILE__ 永久不等 → 全量毒化。
        $needBanner = !$this->config->get('no_banner');
        $hasPoison = false;
        foreach ($layers as $l) {
            if (($l['name'] ?? '') === 'shell:structpoison') {
                $hasPoison = true;
                break;
            }
        }
        $bannerDone = false;

        foreach ($layers as $layer) {
            if ($needBanner && !$bannerDone && $hasPoison && ($layer['name'] ?? '') === 'shell:structpoison') {
                if ($tokens !== null) {
                    $current = $this->emit($tokens);
                    $tokens = null;
                }
                $current = (new Copyright($this->logger))->inject($current, $this->config, $this->toolName, $this->toolVersion);
                // Confrontation-LLM：反 LLM 注入（须位于毒化/自校验壳之内，纳入指纹）
                if ($this->config->get('confrontation_llm')) {
                    if (!class_exists(LlmConfrontation::class, false)) {
                        require_once __DIR__ . '/Confrontation/LlmConfrontation.php';
                    }
                    $current = (new LlmConfrontation($this->salt))->inject($current, (int) $this->config->get('confrontation_intensity'));
                }
                $bannerDone = true;
            }
            $tNs = $this->report !== null && $this->report->enabled() ? hrtime(true) : 0;
            $current = $this->applyLayer($layer, $tokens, $current);
            // 调试钩子：OBF_LAYER_DUMP=<目录> 时逐层落盘中间产物（定位"哪一层开始出错"）
            $dumpLayers = getenv('OBF_LAYER_DUMP');
            if (is_string($dumpLayers) && $dumpLayers !== '') {
                @mkdir($dumpLayers, 0777, true);
                static $layerSeq = 0;
                @file_put_contents(
                    $dumpLayers . '/' . sprintf('%02d_', ++$layerSeq) . preg_replace('/[^a-z0-9_]/i', '_', (string) ($layer['name'] ?? 'x')) . '.php',
                    $current
                );
            }
            if ($tNs > 0) {
                $this->report->add(
                    (string) ($layer['name'] ?? 'layer'),
                    ((float) hrtime(true) - (float) $tNs) / 1e6,
                    strlen($current)
                );
            }
            // 外壳绑定标记（VM 高级环境自检的外侧锚点）：必须紧随 shell:vm 之后注入。
            // 位置约束三条同时成立：
            //   1) 在 VM 产物【之外】—— 落在其 <?php 之后、VM 闭包之前，运行期先 define 再跑 VM；
            //   2) 在后续 eval/gz 载荷【之内】—— 后面才被编码壳裹进密文，明文文件里看不到；
            //   3) 在 anti_tamper 应用【之前】—— 纳入其基线哈希，改一个字节即触发自校验。
            // 分层模式下 VM 由 shell:vm 层启用（vm 配置键未必为真），故不能用 $this->vm 判定。
            if ($this->selfcheck && !$bindingInjected && ($layer['name'] ?? '') === 'shell:vm') {
                $current = $this->injectShellBinding($current);
                $bindingInjected = true;
                if (is_string($dumpLayers) && $dumpLayers !== '') {
                    @file_put_contents(
                        rtrim($dumpLayers, '/') . '/' . sprintf('%02d_bound_after_vm.php', $layerSeq),
                        $current
                    );
                }
            }
        }
        if ($tokens !== null) {
            $current = $this->emit($tokens);
        }
        // 文件头引擎信息（除非关闭）—— 与旧管线一致
        if ($needBanner && !$bannerDone) {
            $current = (new Copyright($this->logger))->inject($current, $this->config, $this->toolName, $this->toolVersion);
            if ($this->config->get('confrontation_llm')) {
                if (!class_exists(LlmConfrontation::class, false)) {
                    require_once __DIR__ . '/Confrontation/LlmConfrontation.php';
                }
                $current = (new LlmConfrontation($this->salt))->inject($current, (int) $this->config->get('confrontation_intensity'));
            }
        }
        return $current;
    }

    /**
     * shell 层顺序规整（防"外壳可被整体剥离"）：
     *  - 反调试（shell:anti_debug）/ 防 hook eval（shell:anti_hook）无明文锚点依赖，
     *    移到最内层（数组最前、最先应用），让 gz / eval / vm 等编码壳把它们裹进密文——
     *    攻击者必须先破壳才能看到，更无从"整段删除代码块"让保护蒸发；
     *  - 自校验防篡改（shell:anti_tamper）与授权绑定（shell:license）必须位于所有编码壳
     *    之外（数组最后、最后应用）：anti_tamper 守卫行以明文锚点（$x=__FILE__;）定位自身，
     *    若被编码壳吞进密文，运行期 strpos 找不到锚点会误报"被篡改"并终止，故明文锚点须可见。
     *
     * 已知约束：anti_tamper 因上述设计无法内埋，是相对薄弱的一环；如需彻底藏匿，
     * 须重构其自定位机制（如改为校验内存中已解码区段，而非读 __FILE__ 明文锚点）。
     *
     * 数组越靠后 = 越外层（每层把整段 $code 再包一层），故 head 最内、tail 最外。
     *
     * @param array<int,array{name:string,params:array,inject:array}> $layers
     * @return array<int,array{name:string,params:array,inject:array}>
     */
    private function orderShellLayers(array $layers): array
    {
        // 最内层（最先应用，被后续编码壳包裹藏入密文）
        $innermost = ['shell:anti_debug' => true, 'shell:anti_hook' => true];
        // 次外层：蜜罐钓鱼区 + 结构毒化壳。二者必须在 anti_tamper【之内】：
        //  - anti_tamper 的守卫行以明文锚点自定位，必须位于文件最外层；
        //  - 毒化壳只对自己标记区段做指纹（见 StructPoison），anti_tamper 前置的
        //    守卫行 / 尾部终结符落在标记之外，因此两层可叠加互不破坏。
        $preTail = ['shell:honeypot' => true, 'shell:structpoison' => true];
        // 最外层（最后应用）：anti_tamper/license 明文锚点须在文件里可见
        $outermost = ['shell:anti_tamper' => true, 'shell:license' => true];
        $head = [];
        $keep = [];
        $pre = [];
        $tail = [];
        foreach ($layers as $layer) {
            $name = $layer['name'] ?? '';
            if (isset($innermost[$name])) {
                $head[] = $layer;
            } elseif (isset($outermost[$name])) {
                $tail[] = $layer;
            } elseif (isset($preTail[$name])) {
                $pre[] = $layer;
            } else {
                $keep[] = $layer;
            }
        }
        return array_merge($head, $keep, $pre, $tail);
    }

    // ============================================================
    //  换行缠绕配额分摊（NewlinePoison）
    // ============================================================
    //
    //  规则（1.0.9）：换行总数 = ceil(输入源码字节数 / newline_poison_divisor)，默认 1/5。
    //  这些换行**全部插进代码内部**，并按"每一层壳"平均分摊：每层壳包裹前先注入自己那一份，
    //  于是换行散落在 vm/eval/gz/毒化/自校验…各层之间，而不是集中成一段可被整体删除的死区。
    //  越内层的换行会被后续壳一并加密进密文，删掉即改动密文/指纹 → 触发毒化。
    //  未能落地的余量（候选边界不足等）兜底到**文件头部**（紧跟 <?php 之后）：
    //  头部是美化/清空行时最先被删的位置，比尾部死区更容易被误删。

    /** @var array<int,string> 尚未消费的分摊点（按管线顺序） */
    private array $nlPoints = [];
    private int $nlBase = 0;
    private int $nlTick = 0;
    private int $nlRem = 0;
    private int $nlCarry = 0;
    private bool $nlActive = false;

    /**
     * 计算本次运行的分摊计划。
     *
     * @param int                 $bytes  输入源码字节数（0 = 不启用）
     * @param array<int,string>   $points 分摊点（按管线顺序，须全部位于指纹/自校验壳之前）
     */
    private function nlInit(int $bytes, array $points): void
    {
        $this->nlPoints = array_values($points);
        $this->nlBase = 0;
        $this->nlTick = 0;
        $this->nlRem = 0;
        $this->nlCarry = 0;
        $this->nlActive = false;
        if ($bytes <= 0 || $this->nlPoints === []) {
            return;
        }
        if (!class_exists(NewlinePoison::class, false)) {
            require_once __DIR__ . '/Encode/NewlinePoison.php';
        }
        $total = NewlinePoison::targetFor($bytes, [
            'divisor' => (int) $this->config->get('newline_poison_divisor'),
            'min'     => (int) $this->config->get('newline_poison_min'),
        ]);
        if ($total <= 0) {
            return;
        }
        $cnt = count($this->nlPoints);
        $this->nlBase = intdiv($total, $cnt);
        $this->nlRem = $total % $cnt;
        $this->nlActive = true;
        $this->logger->debug(sprintf(
            '换行缠绕配额：输入 %d 字节 → 共 %d 个换行，分摊到 %d 层壳（每层 %d%s）',
            $bytes,
            $total,
            $cnt,
            $this->nlBase,
            $this->nlRem > 0 ? " + 前 {$this->nlRem} 层各多 1" : ''
        ));
    }

    /**
     * 散装（非分层）管线的分摊点，顺序须与下面的包裹顺序一致。
     * @return array<int,string>
     */
    private function nlPlanSingle(): array
    {
        $pts = ['phpver'];
        if ($this->config->get('anti_debug')) {
            $pts[] = 'anti_debug';
        }
        if ($this->config->get('anti_hook')) {
            $pts[] = 'anti_hook';
        }
        if ($this->config->get('vm')) {
            $pts[] = 'vm';
        }
        if ($this->config->get('eval')) {
            $pts[] = 'eval';
        }
        if ($this->config->get('gz')) {
            $pts[] = 'gz';
        }
        if ((int) $this->config->get('junk_funcs') > 0) {
            $pts[] = 'junk';
        }
        if ((int) $this->config->get('honeypot') > 0) {
            $pts[] = 'honeypot';
        }
        if ($this->config->get('newline_poison')) {
            $pts[] = 'newline_poison';
        }
        if ($this->config->get('struct_poison')) {
            $pts[] = 'structpoison';
        }
        return $pts;
    }

    /**
     * 分层管线的分摊点：所有 shell:* 层，但排除 anti_tamper / license
     * （它们位于最外层且自带区段哈希，其后再插换行会让运行期哈希失配）。
     *
     * @param array<int,array{name:string,params:array,inject:array}> $layers 已排序的层
     * @return array<int,string>
     */
    private function nlPlanLayered(array $layers): array
    {
        $pts = [];
        foreach ($layers as $l) {
            $name = (string) ($l['name'] ?? '');
            if (LayerRegistry::kind($name) !== 'shell') {
                continue;
            }
            $key = substr($name, 6);
            if ($key === 'anti_tamper' || $key === 'license') {
                continue;
            }
            $pts[] = $key;
        }
        return $pts;
    }

    /**
     * 在某一层壳包裹前注入"本层分内的换行"。
     * 返回值：注入了换行的代码；未命中分摊点 / 注入失败则原样返回（配额转入后续层）。
     */
    private function poisonTick(string $code, string $key): string
    {
        // 封死壳：结构指纹毒化 / 自校验防篡改 / 授权绑定会把"当时的文件字节"写进指纹或
        // 区段哈希，其后哪怕只多一个换行，运行期校验也会失配（解出乱码 / 误报被篡改）。
        // 故在它们之前把未落地的配额一次性兜到文件头部，然后彻底停止注入。
        $sealing = ($key === 'structpoison' || $key === 'anti_tamper' || $key === 'license');
        if ($sealing) {
            $code = $this->poisonFlushHead($code, $key);
        }
        if (!$this->nlActive) {
            return $code;
        }
        $idx = array_search($key, $this->nlPoints, true);
        if ($idx === false) {
            if ($sealing) {
                $this->nlActive = false;
            }
            return $code; // 不是分摊点（或已消费过）
        }
        // 该点消费掉：即便本层注入失败也不再重复（避免同一层被注入两份）
        array_splice($this->nlPoints, $idx, 1);
        $isLast = $this->nlPoints === [];   // 最后一个点：余量兜到头部

        $share = $this->nlBase + ($this->nlTick < $this->nlRem ? 1 : 0);
        $this->nlTick++;
        $carry = $this->nlCarry;
        $this->nlCarry = 0;
        $head = 0;
        if ($isLast) {
            $head = $carry;           // 兜底：头部块
        } else {
            $share += $carry;         // 其余点：把上一层的余量就地吸收
        }
        if ($share <= 0 && $head <= 0) {
            if ($sealing) {
                $this->nlActive = false;
            }
            return $code;
        }

        if (!class_exists(NewlinePoison::class, false)) {
            require_once __DIR__ . '/Encode/NewlinePoison.php';
        }
        $np = new NewlinePoison($this->logger, $this->salt);
        $out = $np->wrap($code, [
            'count'        => max(0, $share),
            'head'         => max(0, $head),
            'string_ratio' => 0.4,
            'seed_tag'     => $key,
        ]);
        if ($np->lastCount <= 0 || $out === $code) {
            $this->nlCarry += $share + $head;
            if ($sealing) {
                $this->nlActive = false;
            }
            return $code;
        }
        $check = (new Validator($this->logger))->checkSyntaxString($out);
        if (!$check['ok']) {
            $this->logger->debug("[换行缠绕:{$key}] 产物未通过 php -l，本层注入回滚（配额转后续层）");
            $this->nlCarry += $share + $head;
            if ($sealing) {
                $this->nlActive = false;
            }
            return $code;
        }
        $this->nlCarry += max(0, $share + $head - $np->lastCount);
        if ($sealing) {
            $this->nlActive = false; // 已进指纹/哈希区，之后一个字节都不能再动
        }
        $this->logger->debug(sprintf('换行缠绕[%s]：本层注入 %d 个', $key, $np->lastCount));
        return $out;
    }

    /**
     * 任意 shell 层包裹前的统一注入点：先投互斥注释，再注换行缠绕。
     * 两者都必须发生在【指纹/自校验壳之前】——那之后任何字节改动都会让运行期校验失配。
     */
    private function injectTicks(string $code, string $key): string
    {
        $code = $this->mutualTick($code, $key);
        return $this->poisonTick($code, $key);
    }

    /**
     * 注入「外壳绑定标记」：在最外层、一切编码壳之外（先于 VM/eval/gz 解码逻辑）定义盐派生的
     * 全局常量，并紧跟一个守卫——标记缺失/不匹配即终止（外壳反调试加强：脱壳检测）。
     * 完整混淆文件运行时标记先就位，VM 运行期自检 / 反调试守卫据此区分「完整文件」与
     * 「VM 内层被抠出独立运行 / 标记 define 被删除」。仅 vm+vm_selfcheck 开启时调用。
     */
    private function injectShellBinding(string $code): string
    {
        $inject = ShellBinding::defineSource($this->salt) . "\n" . ShellBinding::guardSource($this->salt) . "\n";
        // 必须落在 declare(strict_types=1) / namespace 序言【之后】：若直接插在开标签后，
        // 会把序言挤成非首语句 → 产物致命错误（strict_types / namespace 头部约束）。
        // DeclareHoist::split() 给出的前缀正是"开标签 + 前导 declare/namespace"。
        $parts = DeclareHoist::split($code);
        if ($parts['prefix'] === '') {
            return "<?php\n" . $inject . $parts['body'];
        }
        return rtrim($parts['prefix']) . "\n" . $inject . $parts['body'];
    }

    /** 互斥注释的投放开关（结构毒化壳之后必须关闭，否则指纹失配） */
    private bool $mcActive = true;
    /** 结构毒化壳是否参与本次构建（配置开关或分层里的 shell:structpoison） */
    private ?bool $spActive = null;
    /** 是否启用外壳绑定 / 脱壳检测（vm + vm_selfcheck 同时开启时为真） */
    private bool $selfcheck = false;

    /**
     * 本次构建是否启用结构指纹毒化壳。
     *
     * 两种表达方式都要认：散装键 `struct_poison=true`，以及分层/预设里的 `shell:structpoison` 层。
     * 结果缓存，避免每次注入都扫一遍层表。
     */
    private function structPoisonActive(): bool
    {
        if ($this->spActive !== null) {
            return $this->spActive;
        }
        if ($this->config->get('struct_poison')) {
            return $this->spActive = true;
        }
        foreach ((array) $this->config->getLayers() as $layer) {
            if (is_array($layer) && ($layer['name'] ?? '') === 'shell:structpoison') {
                return $this->spActive = true;
            }
        }
        return $this->spActive = false;
    }

    /**
     * 互斥注释（Confrontation 家族）：把"互相打脸"的成对注释投进【壳内部】。
     * 越往后投放的注释会被更外层的壳再加密一层，明文文件里看不到、解开才读到。
     */
    private function mutualTick(string $code, string $key): string
    {
        if (!$this->mcActive || !$this->config->get('mutual_comments')) {
            return $code;
        }
        // 结构毒化壳一旦启用，壳内载荷就是【不可 lint 的不透明串】：注释被投进载荷后，
        // 语法仍然合法、`php -l` 也查不出来，但内层解码结果会错位（gzinflate 拿到坏数据）
        // → 产物静默零输出。该组合（结构毒化 + 互斥注释）在整站 high/max 上可稳定复现，
        // 故此处直接跳过注释投放：宁可少一层"娱乐性注释"，也不能产出跑不起来的产物。
        if ($this->structPoisonActive()) {
            return $code;
        }
        $sealing = ($key === 'structpoison' || $key === 'anti_tamper' || $key === 'license');
        $intensity = max(1, min(3, (int) $this->config->get('mutual_intensity')));
        $pairs = [1 => 3, 2 => 6, 3 => 12][$intensity];
        if (!class_exists(MutualComments::class, false)) {
            require_once __DIR__ . '/Confrontation/MutualComments.php';
        }
        try {
            $out = (new MutualComments($this->logger, $this->salt))->inject($code, $pairs, $key);
        } catch (Throwable $e) {
            $this->logger->debug("[互斥注释:{$key}] 注入失败，跳过：" . $e->getMessage());
            $out = $code;
        }
        if ($sealing) {
            $this->mcActive = false; // 已进指纹区，此后一个字节都不能再动
        }
        return $out;
    }

    /**
     * 兜底：把所有未落地的换行配额一次性补到文件头部（紧跟 <?php 之后）。
     * 必须在指纹/自校验壳之前调用，否则会破坏其区段哈希。
     *
     * @param string $tag 日志标记（说明是在哪个壳之前兜底的）
     */
    private function poisonFlushHead(string $code, string $tag = ''): string
    {
        if (!$this->nlActive || $this->nlCarry <= 0) {
            return $code;
        }
        $n = $this->nlCarry;
        $this->nlCarry = 0;
        if (!class_exists(NewlinePoison::class, false)) {
            require_once __DIR__ . '/Encode/NewlinePoison.php';
        }
        $np = new NewlinePoison($this->logger, $this->salt);
        $out = $np->wrap($code, ['count' => 0, 'head' => $n, 'seed_tag' => 'head:' . $tag]);
        if ($np->lastCount <= 0) {
            return $code;
        }
        $check = (new Validator($this->logger))->checkSyntaxString($out);
        if (!$check['ok']) {
            return $code;
        }
        $this->logger->debug(sprintf('换行缠绕兜底：头部补 %d 个（%s 之前）', $np->lastCount, $tag !== '' ? $tag : '末层'));
        return $out;
    }

    /**
     * @param array{name:string,params:array,inject:array} $layer
     * @param array<int,mixed>|null $tokens 引用：连续 token 层在此累积
     */
    private function applyLayer(array $layer, ?array &$tokens, string $code): string
    {
        $name = $layer['name'];
        $kind = LayerRegistry::kind($name);
        if ($kind === null) {
            $this->logger->warn("未知分层层名，跳过: {$name}");
            return $code;
        }
        // 每层参数经 LayerDescriptor 归一化（补默认值/夹取范围）+ 校验（未知参数告警）
        $params = LayerDescriptor::normalize($name, $layer['params']);
        foreach (LayerDescriptor::validate($name, $layer['params']) as $w) {
            $this->logger->warn($w);
        }
        // 分层层定义里 inject 键可省略（手写 JSON / 从旧版本迁移的配置都不带它），
        // 直接取会抛 "Undefined array key "inject""。缺省按"无注入"处理。
        $inject = $layer['inject'] ?? [];
        $before = $code; // 安全点：任何失败都回退到这一层开始前的已知有效源码
        try {
            if ($kind === 'token') {
                if ($tokens === null) {
                    $tokens = Parser::tokenize($code);
                }
                $this->applyTokenLayer($name, $params, $tokens);
                return $code; // token 流继续累积，暂不落地
            }
            // shell / inject 层：先把累积 token 落地为源码
            if ($tokens !== null) {
                $code = $this->emit($tokens);
                $tokens = null;
            }
            if ($kind === 'shell') {
                $key = substr($name, 6);
                // 换行缠绕：每层壳包裹前注入本层分内的一份（散落各层，而非集中于尾部）
                $code = $this->injectTicks($code, $key);
                if ($name === 'shell:newline_poison' && $this->nlActive) {
                    // 本层配额已由 poisonTick 注入，避免重复注入
                } else {
                    $code = $this->applyShellLayer($name, $params, $code);
                }
                // v1.2.4 逐壳层激进变换：对本层新生成的解码逻辑再施加一次逻辑恒等重组。
                // 内层载荷已被编码为长字符串（受 maxlen 保护不改），只有解码逻辑被变换。
                // 必须在内联/自保护之前做——让后续层把新引入的恒等积木再裹一层。
                $code = $this->logicShellIfNeeded($code, $name);
                // 逐层内联：把本层壳新生成的解码逻辑里的函数调用也内联成模块函数。
                // shell:module_link 本身就是内联层，跳过避免同层做两遍。
                if ($this->config->get('inline_each_layer')
                    && $name !== 'shell:module_link'
                    && !isset(self::INLINE_SKIP_LAYERS[$name])) {
                    $code = $this->inlineLayer($code);
                }
                // 序言归一：前序壳层若把 declare(strict_types=1)/namespace 推离首位（守卫代码
                // 插到声明之前），在此把序言语句提到 <?php 之后最前，避免
                // "strict_types declaration must be the very first statement"。
                $code = DeclareHoist::reconcile($code);
                // 逐层壳自保护：每层壳解码逻辑再被外层混淆护住（破解需先破外层混淆）
                $code = $this->shieldIfNeeded($code, $name);
            }
            $code = $this->applyInject($inject, $code);
        } catch (Throwable $e) {
            $this->logger->warn("[层 {$name}] 执行异常，回滚到上一层: " . $e->getMessage());
            $tokens = null;
            return $before;
        }
        $check = (new Validator($this->logger))->checkSyntaxString($code);
        if (!$check['ok']) {
            $this->logger->warn("[层 {$name}] 产物未通过 php -l，回滚到上一层");
            $tokens = null;
            return $before;
        }
        return $code;
    }

    /** @param array<int,mixed> $tokens */
    private function applyTokenLayer(string $name, array $params, array &$tokens): void
    {
        $cfg = $this->layerConfig($name, $params);
        $ctx = [];
        switch ($name) {
            case 'var':
                $tokens = (new VariableObfuscator($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'varpack':
                $tokens = (new TopVarPacker($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'func':
                $tokens = (new FunctionObfuscator($this->salt, $this->logger, $this->symbols))->process($tokens, $cfg, $ctx);
                if ($cfg->get('func_call_enc')) {
                    $tokens = (new FunctionCallEncoder($this->logger))->process($tokens, $cfg, $ctx);
                }
                break;
            case 'class':
                $tokens = (new ClassObfuscator($this->salt, $this->logger, $this->symbols))->process($tokens, $cfg, $ctx);
                break;
            case 'controlflow':
                $tokens = (new ControlFlowObfuscator($this->logger, $this->salt))->process($tokens, $cfg, true);
                $tokens = (new GotoObfuscator($this->logger, $this->salt))->process($tokens, $cfg, true);
                break;
            case 'statemachine':
                $tokens = (new StateMachineObfuscator($this->logger, $this->salt))->process($tokens, $cfg, true);
                break;
            case 'number':
                $tokens = (new NumberEncoder($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'string':
                if ($cfg->get('str_xor')) {
                    $tokens = (new StringRuntimeAssembler($this->salt, $this->logger))->process($tokens, $cfg);
                } else {
                    $tokens = (new StringEncoder($this->salt, $this->logger))->process($tokens, $cfg);
                }
                break;
            case 'comment':
                $tokens = (new CommentRemover($this->logger))->process($tokens, $cfg);
                break;
            case 'stat':
                $tokens = (new StatHook($this->logger))->process($tokens, $cfg);
                break;
            case 'ws':
                $tokens = (new Whitespace($this->logger))->process($tokens, $cfg);
                break;
            case 'junk_runtime':
                $tokens = (new GeneralJunk($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'dead':
                $tokens = (new DeadCodeInjector($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'semantic':
                $tokens = (new SemanticRewriter($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'token':
                $tokens = (new TokenObfuscator($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'anti_ast':
                $tokens = (new AntiAst($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'constfold':
                $tokens = (new ConstFolder($this->logger))->process($tokens, $cfg);
                break;
            case 'funcsplit':
                $tokens = (new FunctionSplitter($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'decoy':
                $tokens = (new DecoyBranches($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'envgate':
                $tokens = (new EnvGate($this->salt, $this->logger))->process($tokens, $cfg);
                break;
            case 'logic':
                $tokens = (new LogicRewriter($this->salt, $this->logger, (int) $cfg->get('logic_intensity')))
                    ->process($tokens, $cfg);
                break;
        }
    }

    /**
     * 由层 params 派生该层的临时 Config（合并全局配置 + 本层参数映射后的配置键）。
     */
    private function layerConfig(string $name, array $params): Config
    {
        $map = [];
        switch ($name) {
            case 'var':
                $map['var_length'] = (int) ($params['length'] ?? 8);
                break;
            case 'varpack':
                $map['var_pack']          = true;
                $map['var_pack_segments'] = (int) ($params['segments'] ?? 3);
                $map['var_pack_min']      = (int) ($params['min'] ?? 3);
                break;
            case 'func':
                $map['func_length'] = (int) ($params['length'] ?? 10);
                $map['func_call'] = (bool) ($params['call'] ?? false);
                $map['func_call_enc'] = (bool) ($params['enc'] ?? false);
                break;
            case 'class':
                // 类名混淆的【唯一总开关】是全局 class_obf：
                //  - 工程模式（ProjectBuilder）强制 class_obf=false → 即便预设含 class 层
                //    on:true 也不改名（改名会破坏 PSR-4「命名空间+文件名」约定，框架按原名
                //    找不到类）；
                //  - 单文件模式：--class-obf 显式开启，或预设含 class 层 on:true 时由
                //    Config::fromPreset / fromLayeredJson 提升为全局 true（见对应注释）。
                // 两者以全局 class_obf 为准，避免"预设层 on 覆盖工程模式强制关闭"的回归。
                $map['class_obf'] = (bool) ($params['on'] ?? false) && (bool) $this->config->get('class_obf');
                break;
            case 'controlflow':
                $map['cfg'] = $params['cfg'] ?? 'medium';
                $map['goto'] = (int) ($params['goto'] ?? 0);
                $map['goto_cpx'] = (int) ($params['goto_cpx'] ?? 0);
                $map['goto_trap'] = (int) ($params['trap'] ?? 2);
                break;
            case 'statemachine':
                $map['sm_complexity'] = (int) ($params['complexity'] ?? 8);
                $map['sm_passes']     = (int) ($params['passes'] ?? 2);
                $map['sm_traps']      = (int) ($params['traps'] ?? 2);
                $map['sm_opaque']     = (bool) ($params['opaque'] ?? true);
                break;
            case 'constfold':
                $map['const_fold']       = true;
                $map['const_fold_level'] = (int) ($params['level'] ?? 2);
                break;
            case 'funcsplit':
                $map['func_split']       = true;
                $map['func_split_level'] = (int) ($params['level'] ?? 1);
                $map['func_split_max']   = (int) ($params['max'] ?? 64);
                break;
            case 'decoy':
                $map['decoy']       = true;
                $map['decoy_level'] = (int) ($params['level'] ?? 2);
                break;
            case 'envgate':
                $map['envgate']         = true;
                $map['envgate_max']     = (int) ($params['max'] ?? 8);
                $map['envgate_version'] = (bool) ($params['version'] ?? true);
                $map['envgate_time']    = (bool) ($params['time'] ?? true);
                $map['envgate_debug']   = (bool) ($params['debug'] ?? true);
                $map['envgate_include'] = (bool) ($params['include'] ?? true);
                break;
            case 'number':
                $map['num_enc'] = (bool) ($params['on'] ?? false);
                break;
            case 'string':
                $map['str_xor'] = (bool) ($params['xor'] ?? false);
                $map['str_length'] = (int) ($params['length'] ?? 0);
                $map['var_split'] = (int) ($params['split'] ?? 1);
                break;
            case 'comment':
                $map['no_comments'] = true;
                break;
            case 'stat':
                $map['stat_hook'] = true;
                break;
            case 'ws':
                $map['strip_newline'] = true;
                $map['compress'] = true;
                break;
            case 'junk_runtime':
                $map['junk_intensity'] = (int) ($params['intensity'] ?? 1);
                $map['junk_fake_b64']  = (bool) ($params['fake_b64'] ?? true);
                $map['junk_fake_echo'] = (bool) ($params['fake_echo'] ?? true);
                break;
            case 'dead':
                $map['insert_dead']  = true;
                $map['dead_density'] = (int) ($params['density'] ?? 3);
                break;
            case 'semantic':
                $map['semantic']          = true;
                $map['semantic_strength'] = (int) ($params['strength'] ?? 2);
                break;
            case 'token':
                $map['token_obf']     = true;
                $map['token_case']    = (bool) ($params['case'] ?? true);
                $map['token_literal'] = (bool) ($params['literal'] ?? true);
                $map['token_quote']   = (bool) ($params['quote'] ?? true);
                $map['token_heredoc'] = (bool) ($params['heredoc'] ?? false);
                $map['token_decoy']   = (int) ($params['decoy'] ?? 3);
                break;
            case 'anti_ast':
                $map['anti_ast'] = true;
                break;
            case 'logic':
                $map['logic'] = true;
                $map['logic_intensity'] = (int) ($params['intensity'] ?? 2);
                $map['logic_decoy']     = (bool) ($params['decoy'] ?? false);
                $map['logic_fake_tail'] = (bool) ($params['fake_tail'] ?? false);
                $map['logic_extreme']   = (bool) ($params['extreme'] ?? false);
                $map['logic_minify']    = (bool) ($params['minify'] ?? false);
                $map['logic_wild']      = (bool) ($params['wild'] ?? false);
                $map['logic_cheap']     = (bool) ($params['cheap'] ?? $this->config->get('logic_cheap', true));
                $map['logic_loop_light']     = (bool) ($params['loop_light'] ?? $params['loop_hoist'] ?? $this->config->get('logic_loop_light', true));
                $map['logic_loop_threshold'] = (int) ($params['loop_threshold'] ?? $this->config->get('logic_loop_threshold', 20));
                break;
        }
        return new Config(array_merge($this->config->all(), $map));
    }

    private function applyShellLayer(string $name, array $params, string $code): string
    {
        $key = LayerRegistry::shellKey($name);
        switch ($key) {
            case 'vm':
                return $this->shellVm($params, $code);
            case 'module_link':
                return $this->shellModuleLink($params, $code);
            case 'eval':
                $evalLayers = max(1, (int) ($params['layers'] ?? 3));
                $es = new EvalShell($this->salt, $this->logger);
                $fp = $this->srcHasTopReturn; // v1.2.7：原始输入的顶层 return 判据，跨层稳定透传
                if (!$this->config->get('inline_each_layer')) {
                    return $es->wrap($code, $evalLayers, 0, $fp);
                }
                // 逐层内联：多层 EVAL 的【每一个子层】包裹后都单独做一次模块链接，
                // 让每层壳的解码调用都被内联，而不是只有最内层有内联函数。
                for ($ei = 0; $ei < $evalLayers; $ei++) {
                    $code = $es->wrap($code, 1, $ei, $fp);
                    $code = $this->inlineLayer($code);
                }
                return $code;
            case 'gz':
                return (new GzEncoder($this->logger, $this->salt))->wrap($code, [
                    'decoy'  => (bool) ($params['decoy'] ?? true),
                    'chunks' => (int) ($params['chunks'] ?? 3),
                    'force_propagate' => $this->srcHasTopReturn,
                ]);
            case 'anti_debug':
                // 外壳绑定 / 脱壳检测探针（'shell' 组）：分层模式是否注入绑定标记由 shell:vm 层
                // 决定（见 runLayered），故在此按 $this->selfcheck 自动并入，而非指望预设手写——
                // LayerDescriptor 的 T_LIST 白名单会静默丢弃未登记的组名，手写并不可靠。
                // 该组只在 anti_debug 位于 VM 内层时才有意义：抠出 VM 内层独立运行 → 标记消失 → 终止。
                $probes = (string) ($params['probes'] ?? 'ext,func,ini,env,sapi,trace,proc');
                $list = [];
                foreach (explode(',', $probes) as $p) {
                    $p = trim($p);
                    if ($p !== '' && !in_array($p, $list, true)) {
                        $list[] = $p;
                    }
                }
                if ($this->selfcheck) {
                    if (!in_array('shell', $list, true)) {
                        $list[] = 'shell';
                    }
                } else {
                    // 绑定标记未注入 → 'shell' 组永远判定"脱壳" → 产物一运行就 exit(1)
                    $list = array_values(array_filter($list, fn ($p) => $p !== 'shell'));
                }
                return (new AntiDebug($this->salt, $this->logger))->wrap($code, [
                    'probes'     => $list,
                    'intensity'  => (int) ($params['intensity'] ?? 2),
                    'response'   => (string) ($params['response'] ?? 'exit'),
                    'multipoint' => (bool) ($params['multipoint'] ?? false),
                ]);
            case 'anti_hook':
                return (new AntiHookEval($this->salt, $this->logger))->wrap($code, [
                    'strict' => (bool) ($params['strict'] ?? true),
                ])['code'];
            case 'anti_strip':
                if (!class_exists(AntiStrip::class, false)) {
                    require_once __DIR__ . '/ControlFlow/AntiStrip.php';
                }
                return (new AntiStrip($this->salt, $this->logger))->wrap($code, [
                    'depth'    => (int) ($params['depth'] ?? 3),
                    'response' => (string) ($params['response'] ?? 'silent'),
                ]);
            case 'anti_tamper':
                return (new AntiTamper($this->salt, $this->logger))->wrap($code, [
                    'segments'   => (int) ($params['segments'] ?? 4),
                    'shutdown'   => (bool) ($params['shutdown'] ?? true),
                    'chain'      => (bool) ($params['chain'] ?? true),
                    'multipoint' => (bool) ($params['multipoint'] ?? true),
                ], $this->shieldOpts())['code'];
            case 'license':
                $dom = (string) ($params['domain'] ?? '');
                $exp = (string) ($params['expire'] ?? '');
                if ($dom === '' && $exp === '') {
                    return $code;
                }
                return (new LicenseGuard($this->salt, $this->logger))->wrap($code, $dom, $exp)['code'];
            case 'newline_poison':
                if (!class_exists(NewlinePoison::class, false)) {
                    require_once __DIR__ . '/Encode/NewlinePoison.php';
                }
                // 独立使用（未走 Obfuscator 的每层分摊）时，按本层代码字节数算配额
                return (new NewlinePoison($this->logger, $this->salt))->wrap($code, [
                    'bytes'        => strlen($code),
                    'divisor'      => (int) ($params['divisor'] ?? $this->config->get('newline_poison_divisor')),
                    'min'          => (int) ($params['min'] ?? 0),
                    'string_ratio' => (float) ($params['string_ratio'] ?? 0.4),
                    'seed_tag'     => 'layer:newline_poison',
                ]);
            case 'structpoison':
                if (!class_exists(StructPoison::class, false)) {
                    require_once __DIR__ . '/Encode/StructPoison.php';
                }
            return (new StructPoison($this->logger, $this->salt))->wrap($code, [
                'rounds'    => (int) ($params['rounds'] ?? 3),
                'shield'    => (bool) $this->config->get('shell_shield'),
                'intensity' => (int) $this->config->get('shell_shield_intensity'),
            ]);
            case 'honeypot':
                $hpCount = (int) ($params['count'] ?? 0);
                if ($hpCount <= 0) {
                    return $code;
                }
                if (!class_exists(Honeypot::class, false)) {
                    require_once __DIR__ . '/ControlFlow/Honeypot.php';
                }
                return (new Honeypot($this->logger, $this->salt))->inject($code, $hpCount);
            default:
                return $code;
        }
    }

    /**
     * shell:vm 层：把源码编译进自定义 ISA VM（替代旧 VirtualMachine 的 XOR+eval 壳）。
     * 失败时优雅回退（保留未 VM 化的源码，继续后续外壳）。
     */
    private function shellVm(array $params, string $code): string
    {
        $layers = max(1, (int) ($params['layers'] ?? 1));
        $current = $code;
        for ($i = 0; $i < $layers; $i++) {
            $next = $this->shellVmOnce($params, $current);
            // 本层未改变内容（编译失败回退到原样），再套无意义，提前终止。
            if ($i > 0 && $next === $current) {
                break;
            }
            $current = $next;
        }
        return $current;
    }

    /**
     * 模块链接（非 VM 路径，P6 原生版）。
     *
     * 与 VM 路径（buildArtifact 内 ModuleLinker 把模块编译进字节码）同源、同清单，
     * 但产物是【原生 PHP】而非 VM 字节码——用于 low/mid 等非 VM 档位，让模块链接
     * 不再局限于 VM。做法：
     *   1. matchSource 找出源码里命中清单的函数调用位（如 base64_encode / strlen）；
     *   2. 对每个命中模块 inlineSource() 取出原生 PHP 实现，递归内联其静态 include；
     *   3. 传递式：扫描已收集模块源码里是否还引用了其它清单函数（如某模块体内调用了
     *      substr），把那些模块一并内联，保证调用全部落到已定义函数，运行不致命；
     *   4. 把源码调用点改写为模块内真实函数名（strlen -> __mod_strlen），原调用名（含
     *      文件路径 / include 指令）从产物消失；
     *   5. 模块函数定义追加在文件末尾（PHP 函数声明提升，调用点在前亦可解析），被后续
     *      eval / gz 等壳一并加密。
     *
     * 开关：dir 留空时用 effectiveModuleDir()（默认内置模块目录，受 --no-vm-link-modules 关闭）。
     */
    private function shellModuleLink(array $params, string $code, ?string $tag = null): string
    {
        $moduleDir = $this->resolveModuleDir(
            $this->effectiveModuleDir((string) ($params['dir'] ?? ''))
        );
        if ($moduleDir === '' || !is_dir($moduleDir)) {
            return $code;
        }
        if (!class_exists(ModuleLinker::class, false)) {
            require_once __DIR__ . '/Vm/ModuleLinker.php';
        }
        $linker = new ModuleLinker();
        $linker->loadDir($moduleDir);

        // 种子命中（用户源码里的函数调用位）
        $seed = $linker->matchSource($code);
        if ($seed === []) {
            return $code;
        }

        // 逐层内联（inline_each_layer）：每层壳新增的解码逻辑也要把函数调用内联成
        // 模块函数。必须给每层分配独立前缀，否则同一个 __mod_xxx 被多层重复定义会
        // 运行期 "Cannot redeclare function" 致命。前缀由层序号 + salt 派生，同 salt 可复现。
        //
        // 还必须带上**文件**唯一段：模块源码是原样追加到每个产物文件末尾的，若前缀
        // 只由层标签决定，整站混淆时 common.php / provider.php / 每个 controller 都会
        // 定义同一个 `__mlmodule_link___mod_sha1`——同一请求 include 到第二个文件就
        // `Cannot redeclare function`（TP8 实测 HTTP 500）。加上文件派生段后每个产物
        // 自带一套私有名字，跨文件互不干扰；同 salt 同路径可复现。
        $fileTag = $this->srcFile === ''
            ? ''
            : substr($this->salt->deriveHex('module-file|' . $this->srcFile, 3), 0, 6);
        $prefix = $fileTag === '' ? '' : '__ml' . ($tag ?? '') . $fileTag . '_';

        // 传递式收集所有需内联的模块原生源码（含模块间静态 include 递归扁平化）
        $inline = [];   // specName => 原生源码
        $targets = [];  // 模块内真实函数名 => 带本层前缀的名字（含非 __mod_ 前缀的 target）
        $done   = [];   // specName => true
        $queue  = array_values($seed);
        while ($queue !== []) {
            $spec = array_pop($queue);
            $specName = (string) $spec['name'];
            if (isset($done[$specName])) {
                continue;
            }
            $done[$specName] = true;
            $tname = (string) ($spec['target'] ?? '');
            if ($tname !== '' && $prefix !== '') {
                $targets[$tname] = $prefix . $tname;
            }
            $src = $linker->inlineSource($spec);
            if ($src !== null && $src !== '') {
                $inline[$specName] = $src;
                // 模块源码里若引用了其它清单函数，递归内联（传递式，防运行期未定义致命）
                foreach ($linker->matchSource($src) as $subSpec) {
                    if (!isset($done[(string) $subSpec['name']])) {
                        $queue[] = $subSpec;
                    }
                }
            }
        }
        if ($inline === []) {
            return $code;
        }

        // 改写表：命中名（源码调用位原始名）-> 模块内真实函数名
        $rename = [];
        foreach ($seed as $mname => $spec) {
            $target = (string) $spec['target'] !== '' ? (string) $spec['target'] : $mname;
            $rename[$mname] = $prefix . $target;
        }

        // 1) 改写用户源码调用点（token 级，仅函数调用位）
        $code = $this->rewriteCallTargets($code, $rename);

        // 2) 拼接模块源码，并改写其中对其他模块的调用点（传递式场景）
        // inlineSource() 返回的是【去掉 <?php 的纯片段】，直接 tokenize 会被整段当成
        // T_INLINE_HTML、所有 token 级改写静默失效 → 先补开标签，处理完再剥掉。
        $inlineSrc = implode("\n", $inline);
        $wrapped = '<?php ' . $inlineSrc;
        $inlineRename = [];
        foreach ($linker->matchSource($inlineSrc) as $mname => $spec) {
            $target = (string) $spec['target'] !== '' ? (string) $spec['target'] : $mname;
            $inlineRename[$mname] = $prefix . $target;
            if ($target !== '' && $prefix !== '') {
                $targets[$target] = $prefix . $target;
            }
        }
        if ($inlineRename !== []) {
            $wrapped = $this->rewriteCallTargets($wrapped, $inlineRename);
        }
        // 模块源码里的函数【声明名】与模块间互相调用名统一加本层前缀。
        // rewriteCallTargets 会跳过 function 声明位，故这里按实际 target 映射精确改名；
        // 已带前缀的调用点不在映射里，不会被二次加前缀。
        if ($prefix !== '') {
            $wrapped = $this->prefixModuleNames($wrapped, $targets, $prefix);
        }
        $inlineSrc = (string) preg_replace('/^<\?php[ \t\r\n]*/', '', $wrapped, 1);

        foreach ($linker->hits() as $fn => $sn) {
            $this->logger->info("module-link: {$fn} -> 模块[{$sn}]（原生内联）");
        }
        foreach ($linker->skips() as $fn => $reason) {
            $this->logger->warn("module-link 跳过 {$fn}: {$reason}");
        }

        // 函数声明提升：追加在文件末尾即可被前面的调用点解析
        return $code . "\n" . $inlineSrc . "\n";
    }

    /**
     * token 级改写函数调用位点名：仅当 T_STRING 处于"函数调用位"（下一有效 token 是
     * 左括号）且前导不是对象运算符 / 静态 / 声明等时，才替换为目标名。严格对齐
     * ModuleLinker::matchSource 的命中规则，避免误改方法名 / 常量 / 声明等。
     *
     * @param array<string,string> $rename 原名 => 目标名
     */
    private function rewriteCallTargets(string $code, array $rename): string
    {
        if ($rename === []) {
            return $code;
        }
        $toks = Parser::tokenize($code);
        $n = count($toks);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if (is_array($t) && $t[0] === T_STRING && isset($rename[$t[1]])) {
                $prev = $this->prevSigTok($toks, $i);
                if (is_array($prev) && in_array($prev[0], [
                    T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CLASS,
                    T_CONST, T_NS_SEPARATOR, T_USE, T_INSTEADOF, T_GOTO, T_NAMESPACE,
                    T_STRING,
                ], true)) {
                    $out[] = $t;
                    continue;
                }
                if ($this->nextIsCallTok($toks, $i + 1)) {
                    $out[] = [$t[0], $rename[$t[1]], $t[2] ?? 0];
                    continue;
                }
            }
            $out[] = $t;
        }
        return $this->emit($out);
    }

    /**
     * 给一段模块源码里所有 `__mod_` 开头的 T_STRING（函数声明名 / 互相调用名）
     * 加上本层前缀。只按 T_STRING 精确改写，不动字符串字面量与注释。
     */
    private function prefixModuleNames(string $code, array $targets, string $prefix): string
    {
        $toks = Parser::tokenize($code);
        // 模块源码里除 target 主函数外还有辅助函数（如 base64_dec.php 的 __b64_i）。
        // 它们不在 target 映射里，多层内联时会重复定义 → 把所有【函数声明名】一并纳入。
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if (!is_array($t) || $t[0] !== T_FUNCTION) {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $u = $toks[$j];
                if (is_array($u) && in_array($u[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($u === '&') {
                    continue;   // 引用返回
                }
                if (is_array($u) && $u[0] === T_STRING) {
                    $targets[$u[1]] = $prefix . $u[1];
                }
                break;
            }
        }
        foreach ($toks as $i => $t) {
            if (is_array($t) && $t[0] === T_STRING && isset($targets[$t[1]])) {
                $toks[$i] = [T_STRING, $targets[$t[1]], $t[2] ?? 0];
            }
        }
        return $this->emit($toks);
    }

    /** 逐层内联入口：为当前层生成唯一前缀并链接一次模块。 */
    private function inlineLayer(string $code): string
    {
        $tag = dechex($this->layerLinkSeq++) . substr($this->salt->deriveHex('layer-link', 4), 0, 4);
        return $this->shellModuleLink([], $code, $tag);
    }

    /** @param array<int,mixed> $toks @return mixed */
    private function prevSigTok(array $toks, int $i)
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            $t = $toks[$j];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $t;
        }
        return null;
    }

    /** @param array<int,mixed> $toks */
    private function nextIsCallTok(array $toks, int $from): bool
    {
        $n = count($toks);
        for ($j = $from; $j < $n; $j++) {
            $t = $toks[$j];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return is_string($t) && $t === '(';
        }
        return false;
    }

    /**
     * 单层 VM 壳：剥 <?php/?> 后编译为 VM 产物。
     * 嵌套 VM 由 shellVm() 循环回灌本方法实现（每层产物本身以 <?php 开头，可再被剥标签）。
     */
    private function shellVmOnce(array $params, string $code): string
    {
        // 顶层 return（配置 / provider / route / service 等"return 数组"的文件）：VM 壳把整份
        // 代码包进 (function(){ ... })(); ，顶层 return 只会从该 IIFE 返回、被丢弃，include 该项目
        // 文件于是返回 1 而非数组（框架 App::bind(include provider.php) 收到 int → 致命）。这类
        // 文件不走 VM 壳，保留原样（仍经过 token 级混淆），确保顶层 return 语义正确。
        if ($this->srcHasTopReturn || TokenScan::hasTopLevelReturn($code)) {
            // v1.2.7：分层管线上层壳 + token 层会把顶层 return 编码进字符串，
            // 本层 hasTopLevelReturn 可能假阴性。用原始输入判据兜底，确保顶层 return 文件
            // 一律跳过 VM —— VM 把整段代码裹进 IIFE，顶层 return 只从 IIFE 返回并被丢弃，
            // include 退化成 int(1)，框架 config/provider/service 初始化即致命。
            return $code;
        }
        if ($this->srcHasShebang) {
            // v1.2.7：CLI 入口的 shebang 只能位于文件首行由 CLI 解释器跳过。VM 的 PHPRUN
            // 会把代码塞进 eval()，shebang 与随后的 `<?php` 在 eval 内产生裸 `<` token
            // → unexpected token "<"。这类文件跳过 VM，shebang 保持在文件首行的原生语义。
            return $code;
        }
        // 类保留 VM：含类声明的文件走"真实类桩 + 方法体 VM"，保持框架（ThinkPHP 等）
        // 的 class_exists / new $class / 反射 / 依赖注入兼容，同时方法体仍被 VM 保护。
        if (!class_exists(ClassPreservingVm::class, false)) {
            require_once __DIR__ . '/Vm/ClassPreservingVm.php';
        }
        // 已经是"上一层 VM/类保留壳的产物"时，绝不能再把它当成普通源码重新编译：那会把
        // 运行期解释器本身编译成字节码（VM 类语义、$GLOBALS 桥、by-ref 形参数组全都没有
        // 等价表达），实测会静默挂死。嵌套层的正确做法是【不透明载荷嵌套】——整段产物作为
        // 密文载荷，由外层 VM 解码后 _PHPRUN 执行，语义 100% 原生。
        if (str_contains($code, self::VM_ARTIFACT_MARK)
            || str_contains($code, '__awa_vmmethod_') || str_contains($code, '__awa_realcls_')
            || str_contains($code, '__awa_run_') || str_contains($code, '__awa_prog_')) {
            $nested = $this->vmPayloadNest($code, $this->vmOpts($params));
            if ($nested !== null) {
                $this->logger->info('shell:vm 嵌套层：上一层产物作为不透明载荷编入 VM（嵌套层语义与原生产物一致）');
                return $nested;
            }
        }
        if (ClassPreservingVm::hasClasses($code)) {
            $dumpCpv = getenv('OBF_VM_SRC');
            if (is_string($dumpCpv) && $dumpCpv !== '') {
                @mkdir($dumpCpv, 0777, true);
                @file_put_contents(rtrim($dumpCpv, '/') . '/' . date('His') . '_cpv_' . substr(md5($code), 0, 6) . '.php', $code);
            }
            $cp = ClassPreservingVm::wrap($code, $this->vmOpts($params), $this->salt);
            if ($cp !== null && trim($cp) !== '' && $cp !== $code) {
                $dbgOut = getenv('OBF_CPV_OUT');
                if (is_string($dbgOut) && $dbgOut !== '') {
                    @mkdir($dbgOut, 0777, true);
                    @file_put_contents(rtrim($dbgOut, '/') . '/' . date('His') . '_cpvo_' . substr(md5($code), 0, 6) . '.php', $cp);
                }
                return $cp;
            }
        }
        $src = preg_replace('/^\s*<\?php/i', '', $code, 1);
        $src = preg_replace('/\?>\s*$/', '', $src);
        if (trim($src) === '') {
            return $code;
        }
        $opts = $this->vmOpts($params);
        $dumpSrc = getenv('OBF_VM_SRC');
        if (is_string($dumpSrc) && $dumpSrc !== '') {
            @mkdir($dumpSrc, 0777, true);
            @file_put_contents(rtrim($dumpSrc, '/') . '/' . date('His') . '_' . substr(md5($src), 0, 6) . '.php', $src);
            @file_put_contents(rtrim($dumpSrc, '/') . '/' . date('His') . '_' . substr(md5($src), 0, 6) . '.opts.json', json_encode($opts, JSON_UNESCAPED_SLASHES));
        }
        try {
            $__gen = new VmRuntimeGenerator($this->salt);
            $art = $__gen->buildArtifact($src, $opts);
            $__sd = $__gen->superDefs();
            if ($__sd !== []) {
                $this->logger->debug(sprintf('vm-super-isa: 生效 %d 条超级指令 %s',
                    count($__sd),
                    implode(',', array_map(static fn ($op, $m) => $op . '[' . count($m) . ']', array_keys($__sd), $__sd))
                ));
            }
            foreach ($art['includes'] as $w) {
                $this->logger->warn('shell:vm include: ' . $w);
            }
            // P6: ModuleLinker 命中/跳过统计（命中=已内联进 Program，无路径痕迹）
            foreach ($art['linker']['hits'] as $fn => $specName) {
                $this->logger->info("shell:vm module-link: {$fn} -> 模块[{$specName}]（已内联）");
            }
            foreach ($art['linker']['skips'] as $fn => $reason) {
                $this->logger->warn("shell:vm module-link 跳过 {$fn}: {$reason}");
            }
            // 顶层具名函数原生桩：纯 VM 默认只把函数编进字节码表，跨文件直接调用、
            // use function、字符串回调与 function_exists 需要真实 PHP 函数入口。
            if (!class_exists('FunctionStubber', false)) {
                require_once __DIR__ . '/FunctionStubber.php';
            }
            $fuid = 'f' . substr(sha1('fnp#' . $src), 0, 12);
            $phpArt = FunctionStubber::wrapPlain($art['php'], $art['program'] ?? [], $src, $fuid);
            $dbgArtDir = getenv('OBF_VM_ART');
            if (is_string($dbgArtDir) && $dbgArtDir !== '') {
                @mkdir($dbgArtDir, 0777, true);
                @file_put_contents(rtrim($dbgArtDir, '/') . '/' . date('His') . '_' . substr(md5($phpArt), 0, 8) . '.php', $phpArt);
            }
            return $this->markArtifact($phpArt);
        } catch (Throwable $e) {
            // 直接编译失败（典型：带 `namespace X { ... }` 块 / 真实类声明的产物，
            // 这类结构无法等价表达成 VM 字节码）。绝不能"原样返回"——那等于这一层
            // 完全没有保护。改为【不透明载荷嵌套】：把整份源码 base64+gz 后编进 VM，
            // 程序只做 decode + _PHPRUN 执行，语义 100% 原生（namespace/类声明在
            // eval 单元里依旧合法），而字节码仍只有 VM 能跑。
            $nested = $this->vmPayloadNest($code, $opts);
            if ($nested !== null) {
                // 用 warn：降级意味着这个文件没拿到字节码级 VM 保护（只剩载荷外壳），
                // 用户必须能在构建输出里看见，不能静默降级。但同一原因整站只报一次，
                // 否则数百个文件各刷一行，反而把真正要看的信息埋了。
                $why = $e->getMessage();
                if (!isset($this->vmNestSeen[$why])) {
                    $this->vmNestSeen[$why] = true;
                    $this->logger->warn(
                        'shell:vm 未做字节码编译，改走不透明载荷嵌套（源码加密后交 VM 执行，语义不变；'
                        . '同一原因整站只提示一次，逐文件明细见 --verbose）：' . $why
                    );
                } else {
                    $this->logger->debug('shell:vm 载荷嵌套：' . $why);
                }
                return $nested;
            }
            $this->logger->warn('shell:vm 编译失败，回退到未 VM 化代码: ' . $e->getMessage());
            return $code;
        }
    }

    /**
     * 把整份源码作为【不透明载荷】编进 VM：外层字节码只负责 gzinflate+base64 解码与
     * `_PHPRUN` 执行。适用于无法直接编译为 VM 字节码的源码（带 bracketed 命名空间块、
     * 或在 namespace 块里声明真实类的"类保留 VM"产物）——这些结构在 VM 的分类/方法
     * 语义里没有等价表达，但作为字符串载荷执行时与原生完全一致。
     *
     * @param array<string,mixed> $opts 与普通 VM 相同的构建选项（分片/常量池/垃圾指令等照常生效）
     */
    private function vmPayloadNest(string $code, array $opts): ?string
    {
        $src = preg_replace('/^\s*<\?php/i', '', $code, 1);
        $src = preg_replace('/\?>\s*$/', '', (string) $src);
        if (trim((string) $src) === '') {
            return null;
        }
        $dumpNest = getenv('OBF_VM_NEST');
        if (is_string($dumpNest) && $dumpNest !== '') {
            @mkdir($dumpNest, 0777, true);
            @file_put_contents(rtrim($dumpNest, '/') . '/' . date('His') . '_' . substr(md5((string) $src), 0, 6) . '.php', (string) $src);
        }
        $payload = base64_encode((string) gzdeflate((string) $src, 9));
        // 载荷切成若干段再在运行期拼接：单条超长字面量既不利常量池分片，也容易在
        // 编辑器/审计工具里被截断；分段后每段都只是池里的一条密文。
        $pieces = str_split($payload, 8192);
        $expr = '';
        foreach ($pieces as $p) {
            $expr .= ($expr === '' ? '' : '.') . "base64_decode('" . $p . "')";
        }
        $loader = "<?php\n_PHPRUN(gzinflate(" . $expr . "));";
        $loaderSrc = preg_replace('/^\s*<\?php/i', '', $loader, 1);
        // 这段 loader 是【混淆器自己生成的解码管线】，不是用户源码：
        //   - 模块链接（ModuleLinker）只服务于"隐藏用户代码里的内置函数调用"，
        //     对 loader 里的 base64_decode/gzinflate 毫无隐藏收益；
        //   - 代价却极大：内置模块是 PHP 版重实现（base64 逐字符解码），把几万字
        //     节的密文交给它解，运行期从毫秒级劣化到数十分钟（O(n²) 量级），
        //     表现出来就是"嵌套层产物跑不动"。
        // 故 loader 一律不挂模块目录；载荷本身（上一层产物）已在它自己那层完成过
        // 模块内联，这里不损失任何混淆强度。
        $loaderOpts = $opts;
        $loaderOpts['moduleDir'] = '';
        try {
            $art = (new VmRuntimeGenerator($this->salt))->buildArtifact((string) $loaderSrc, $loaderOpts);
        } catch (Throwable $e) {
            return null;
        }
        return $this->markArtifact($art['php']);
    }

    /** 给 VM 产物打上构建标记（供嵌套层识别"这已经是产物"，见 VM_ARTIFACT_MARK）。 */
    private function markArtifact(string $php): string
    {
        if (str_contains($php, self::VM_ARTIFACT_MARK)) {
            return $php;
        }
        return rtrim($php) . "\n" . self::VM_ARTIFACT_MARK . "\n";
    }

    /**
     * P6：折算 ModuleLinker 模块目录。相对路径优先按主文件所在目录解析
     * （与 include 的 baseDir 一致），未登记主文件时按调用方 cwd 原样使用。
     */
    private function resolveModuleDir(string $dir): string
    {
        $dir = trim($dir);
        if ($dir === '') {
            return '';
        }
        if ($dir[0] === '/' || $dir[0] === '\\' || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $dir)) {
            return $dir;
        }
        if ($this->srcFile !== '') {
            $base = dirname($this->srcFile);
            return rtrim($base, '/\\') . '/' . $dir;
        }
        return $dir;
    }

    /** 组装 VM 壳的编译选项（类保留 VM 与普通 VM 共用）。 */
    private function vmOpts(array $params): array
    {
        return [
            'flatten'      => (bool) ($params['flatten'] ?? false),
            'stateMachine' => (bool) ($params['stateMachine'] ?? false),
            'chunks'      => (int) ($params['chunks'] ?? 3),
            'baseDir'     => $this->srcFile !== '' ? dirname($this->srcFile) : '',
            'curFile'     => $this->srcFile,
            'preStubRequires' => $this->originalOnceIncludes,
            // P6: 默认内置模块是常用 C 内置函数的纯 PHP 字节码重实现（base64_dec 等）。
            // 在 shell:vm 里隐式内联它们会把一次 O(1) C 调用变成数万条解释执行的字节码循环
            // （再叠加传递式链接 chr/strlen/substr 模块），实测单次方法慢 60~2500 倍，
            // 自举混淆器自身跑在 VM 里时会被放大成“假死”（几小时跑不完一个文件）。
            // 故内置模块只在显式指定 `modules` / `moduleDir` 层参数或自定义 `vm_linker`
            // 时才链入 shell:vm；原生名称隐藏由加密 natTbl 与 builtinReplace 承担，
            // 需要模块内联混淆时可用 shell:module_link 原生层（零解释器开销）。
            // ModuleLinker / buildArtifact 直接传 moduleDir 的契约保持不变。
            'moduleDir'   => $this->resolveModuleDir($this->vmBytecodeModuleDir($params)),
            'junk'         => (int) ($params['junk'] ?? 0),
            'keychain'       => (bool) ($params['keychain'] ?? false),
            'builtinReplace' => (bool) ($params['builtinReplace'] ?? false),
            'morph'          => (bool) ($params['morph'] ?? false),
            'fakeFog'        => (int) ($params['fakeFog'] ?? 0),
            'probe'          => (int) ($params['probe'] ?? 0),
            'cpool'          => (bool) ($params['cpool'] ?? true),
            // v1.2.8：VM 解释器本体用 Logic 恒等式混淆整数字面量（默认开）
            'vmRuntimeLogic' => (bool) ($params['vmRuntimeLogic'] ?? $this->config->get('vm_runtime_logic', true)),
            // VM 符号密文化（默认开）：程序容器内的类名/方法名/变量名等全部加密落盘，
            // 运行期解包时还原；--no-vm-symbols 关闭后行为与 v1.1.7 逐字节等价。
            'symbols'        => (bool) ($params['symbols'] ?? true),
            'combo'          => max(0, (int) ($params['combo'] ?? (int) $this->config->get('vm_combo'))),
            // 指令集加速条数（0=关）
            'superIsa'       => max(0, (int) ($params['superIsa'] ?? (int) $this->config->get('vm_super_isa'))),
            'isaSplit'       => max(1, min(4, (int) ($params['isaSplit'] ?? (int) $this->config->get('vm_isa_split')))),
            'jit'            => (bool) ($params['jit'] ?? $this->config->get('vm_jit')),
            'inloop'         => (bool) ($params['inloop'] ?? $this->config->get('vm_inloop')),
            'selfcheck'      => (bool) ($params['selfcheck'] ?? $this->selfcheck),
            // 跨文件外部函数签名（refs 等）：仅进 sigCache 不进 funcNames，供 CALL_NATIVE 引用位生成
            'externalFuncSigs' => ($this->symbols !== null && method_exists($this->symbols, 'vmFunctionSigs'))
                ? $this->symbols->vmFunctionSigs() : [],
        ];
    }

    /**
     * P6：折算最终用于 ModuleLinker 的模块目录。
     * 优先级：分层参数 override > 散装键 vm_linker > 内置模块目录（vm_link_modules 开启时）。
     * 全部为空/关闭则返回 ''（不启用模块链接）。
     */
    /**
     * shell:vm 专用的模块目录折算：仅用户显式配置自定义 vm_linker 或层 modules 参数时
     * 才链接字节码模块，默认不隐式附加内置 PHP 重实现模块（见 vmOpts 内说明）。
     */
    private function vmBytecodeModuleDir(array $params = []): string
    {
        $explicit = (string) ($params['modules'] ?? $params['moduleDir'] ?? '');
        if (trim($explicit) !== '') {
            return $this->effectiveModuleDir($explicit);
        }
        if (trim((string) $this->config->get('vm_linker')) !== '') {
            return $this->effectiveModuleDir();
        }
        return '';
    }

    private function effectiveModuleDir(string $override = ''): string
    {
        if (trim($override) !== '') {
            return $this->resolveModuleDir($override);
        }
        $custom = (string) $this->config->get('vm_linker');
        if (trim($custom) !== '') {
            return $this->resolveModuleDir($custom);
        }
        if ((bool) $this->config->get('vm_link_modules')) {
            return $this->defaultModuleDir();
        }
        return '';
    }

    /**
     * P6：包内置模块目录（随产品发布，含 base64 等"原生函数替换"模块）。
     */
    private function defaultModuleDir(): string
    {
        return __DIR__ . '/Module/builtin';
    }

    /**
     * 处理一层的 inject：反调试探针 + 代码片段 / probe 文件注入。
     * @param array<string,mixed> $inject
     */
    private function applyInject(array $inject, string $code): string
    {
        if (($inject['anti_debug'] ?? false) && class_exists('AntiDebug')) {
            $lvl = max(1, min(4, (int) ($inject['anti_debug_level'] ?? 2)));
            $code = (new AntiDebug($this->salt, $this->logger))->wrap($code, ['intensity' => $lvl]);
        }
        return $this->codeInjector()->apply($code, $inject);
    }

    private function codeInjector(): CodeInjector
    {
        if ($this->inj === null) {
            $this->inj = new CodeInjector($this->logger, $this->salt);
        }
        return $this->inj;
    }

    /**
     * 应用一个字符串级外壳；失败时回滚到传入的 $code（上一安全态）。
     */
    private function shell(string $code, string $label, callable $fn, string $layerKey = ''): string
    {
        try {
            $next = $fn($code);
            // 旧管线同样支持逐层内联（每个壳包裹后链接一次）
            if ($this->config->get('inline_each_layer') && $layerKey !== 'module_link'
                && !isset(self::INLINE_SKIP_LAYERS['shell:' . $layerKey])) {
                $next = $this->inlineLayer($next);
            }
        } catch (Throwable $e) {
            $this->logger->warn("{$label}应用失败，回滚：" . $e->getMessage());
            return $code;
        }
        // 序言归一：壳层 wrap 可能把 declare/namespace 推离首位，先修复再校验（完整保留壳，不回退）
        $next = DeclareHoist::reconcile($next);
        // 壳层用严格校验（真跑 php -l）：壳里常带 switch/goto 状态机与 `break N;`，
        // 一旦被后续形态变换改成表达式（`break(44^46)`）就是编译期错误——进程内
        // parser 只做语法解析，抓不到，坏代码会一路进到 eval 载荷里，运行期才 fatal。
        $check = (new Validator($this->logger))->checkSyntaxString($next, true);
        if (!$check['ok']) {
            $this->logger->warn("{$label}产物未通过 php -l，回滚");
            return $code;
        }
        // 逐层壳自保护：对刚包裹好的壳解码逻辑再施加混淆
        $next = $this->shieldIfNeeded($next, $layerKey);
        $this->logger->debug("已应用{$label}");
        return $next;
    }

    /**
     * v1.2.4 逐壳层激进变换（logic_shell）。
     *
     * 对「本层壳包裹后」的整段代码施加一次逻辑恒等重组。内层源码此时已被编码成
     * base64/gz/字节码长串（超过 maxlen 阈值 → 跳过，不改动载荷），因此实际被激进
     * 变换的只有本层新生成的解码逻辑：常量数字 → 恒等积木、比较/布尔 → 面目全非的
     * 等价式、短串 → 多编码还原。效果：攻击者剥开任意一层，看到的解码代码同样是
     * 恒等表达式拼成的"天书"，无法按解码器模板直接理解。
     *
     * 安全约束：
     *   - 跳过指纹/锚点/解释器敏感层（见 LOGIC_SHELL_SKIP_LAYERS）；
     *   - 强制关闭 decoy / fake_tail / extreme / minify（这些在解码逻辑上会插分支、
     *     动用户变量、删注释，风险高且与壳的字节布局冲突），只保留纯恒等重组；
     *   - 逐层强度可配（logic_shell_intensity），默认 2；内部再做 php -l 校验，
     *     任何异常/语法不过都回滚到本层变换前的代码，绝不产出不可运行文件。
     */
    private function logicShellIfNeeded(string $code, string $layerName): string
    {
        if (!$this->config->get('logic_shell')) {
            return $code;
        }
        if (isset(self::LOGIC_SHELL_SKIP_LAYERS[$layerName])) {
            return $code;
        }
        $before = $code;
        try {
            $maxlen = max(0, (int) $this->config->get('logic_shell_maxlen', 512));
            // 逐层变换最低强度 2：intensity=1 仅做数字展开 + 一元 `!` 重组，后者作用在
            // 解码逻辑里的比较链时，会在运行期多层 eval 拼接出的代码里生成非法 `===`
            // 链（静态 php -l 只看最外层解码器，发现不了）。强度 2 起有完整的比较/布尔
            // 重组，经全量验证安全，故把 1 提升到 2。
            $shellIntensity = max(2, min(3, (int) $this->config->get('logic_shell_intensity', 2)));
            $cfg = new Config(array_merge($this->config->all(), [
                'logic'           => true,
                'logic_intensity' => $shellIntensity,
                'logic_decoy'     => false,
                'logic_fake_tail' => false,
                'logic_extreme'   => false,
                'logic_minify'    => false,
                'logic_str_maxlen' => $maxlen,
                // 逐层变换强制不叠加 wild：wild 的深度字符串编码（substr/双层base64/
                // 空串噪声）会被外层壳反复 token 化→递归膨胀，与多层壳链冲突导致构建
                // OOM/超时。wild 只在 logic 层（源码主体、且需避开 VM 档）显式使用。
                'logic_wild'      => false,
            ]));
            $tokens = Parser::tokenize($code);
            $tokens = (new LogicRewriter($this->salt, $this->logger, (int) $cfg->get('logic_intensity')))
                ->process($tokens, $cfg);
            $out = $this->emit($tokens);
            // 严格校验（真跑 php -l）：逐壳变换最容易产出"语法合法但编译不过"的代码
            // （典型：`break 2` 的层级被展开成表达式 → "'break' operator with
            // non-integer operand"），进程内 parser 看不见这类编译期错误。
            $check = (new Validator($this->logger))->checkSyntaxString($out, true);
            if (!$check['ok']) {
                $this->logger->debug("[层 {$layerName}] 逐壳层逻辑变换产物编译不过，回滚本层变换");
            }
            return $check['ok'] ? $out : $before;
        } catch (Throwable $e) {
            $this->logger->warn("[层 {$layerName}] 逐壳层逻辑变换异常，回滚: " . $e->getMessage());
            return $before;
        }
    }

    /**
     * 逐层壳自保护：把刚包裹好的一层壳的解码逻辑再施加一层混淆（ShellProtector），
     * 使攻击者必须先解开【外层壳的混淆】才能读到【内层壳的明文解码逻辑】——
     * 而不是"破一层就直接拿到下一层的源码"。
     *
     * 跳过 / 模式规则（避免破坏自校验）：
     *   - structpoison：壳内自行保护（指纹计算前对自身施保护，见 StructPoison），此处不二次处理；
     *   - anti_tamper：自带区段哈希 + needle 变量名自匹配，禁用"变量重命名"模式，
     *     改用 norename（仅 token 形态 + 语义变换，不动变量名），否则守卫行自定位失配。
     *
     * @param string $layerKey 分层层名（shell:xxx）或散装键（vm/gz/...）
     */
    private function shieldIfNeeded(string $code, string $layerKey): string
    {
        if (!$this->config->get('shell_shield')) {
            return $code;
        }
        // phpver 是"运行时版本守卫"，并非解码壳——它把【整段载荷】裹在最外层，
        // 对其施加 ShellProtector 等于把用户整段源码再混淆一遍（既无意义、又拖慢、且风险高），
        // 故跳过。真正需要"破一层先被恶心一层"的是各解码壳（vm/eval/gz/anti_*/...）。
        if ($layerKey === 'phpver') {
            return $code;
        }
        if ($layerKey === 'shell:structpoison' || $layerKey === 'structpoison') {
            return $code; // 自行保护，跳过
        }
        // newline_poison：壳内仅是换行符，无意义再施保护；且必须保留已注入的换行（否则特征被抹平）
        if ($layerKey === 'shell:newline_poison' || $layerKey === 'newline_poison') {
            return $code;
        }
        // anti_tamper 自带区段哈希（构建期已对【整段主体】求哈希写入守卫），若在封装后再对
        // 整段施加 ShellProtector，主体字节会变 → 运行期区段哈希失配误报篡改。其守卫行已由
        // AntiTamper 内部以 norename 模式自保护，故此处跳过整段保护。
        if ($layerKey === 'shell:anti_tamper' || $layerKey === 'anti_tamper') {
            return $code;
        }
        $mode = ($layerKey === 'shell:anti_tamper' || $layerKey === 'anti_tamper')
            ? 'norename' : 'full';
        $strength = (int) $this->config->get('shell_shield_intensity');
        return ShellProtector::protect($code, $this->salt, $this->logger, $mode, $strength);
    }

    /**
     * 供自保护性壳（StructPoison / AntiTamper）读取"是否对自身施保护 + 强度"的配置，
     * 与 shieldIfNeeded 共享同一组开关，保证行为一致。
     * @return array{shield:bool,intensity:int}
     */
    private function shieldOpts(): array
    {
        return [
            'shield'    => (bool) $this->config->get('shell_shield'),
            'intensity' => (int) $this->config->get('shell_shield_intensity'),
        ];
    }

    private function pipelineOnce(string $code, bool $isLast): string
    {
        $tokens = Parser::tokenize($code);

        // 编译时优化（常量预计算）：必须排在 logic / 反 AST 之前 —— 先把"简单但费力"
        // 的纯字面量算完，再让后面的层去混淆结果；顺序颠倒会让折叠命中率骤降且白做功。
        // 分层路径由 constfold 层负责，散装路径由本 flag 触发。
        if ($this->config->get('const_fold')) {
            $cf = new ConstFolder($this->logger);
            $tokens = $cf->process($tokens, $this->config);
        }

        // 超激进逻辑变换：必须置于变量重命名之前，使新引入的临时变量被 var 层
        // 一并改名；分层路径由 logic 层负责，散装路径由本 flag 触发。
        if ($this->config->get('logic')) {
            $logic = new LogicRewriter($this->salt, $this->logger, (int) $this->config->get('logic_intensity'));
            $tokens = $logic->process($tokens, $this->config);
        }

        // v1.2.6 多变恒真三分支诱饵：排在 logic【之后】、var【之前】。
        // 之后：恒真条件不再被 logic 的恒等重组改写（少一层风险）；
        // 之前：新引入的临时变量被变量重命名层一并改名。
        // 分层路径由 decoy 层负责，散装路径由本 flag 触发。
        if ($this->config->get('decoy')) {
            $decoy = new DecoyBranches($this->salt, $this->logger);
            $tokens = $decoy->process($tokens, $this->config);
        }

        // v1.3.0 运行时环境门闩：排在 logic/decoy【之后】、var【之前】。
        // 之后：我们注入的 if/else 与常量表达式不会再被逻辑层二次改写（少一层风险）；
        // 之前：注入的探针变量会被变量重命名层一并改名，不会留下可读指纹。
        if ($this->config->get('envgate')) {
            $envGate = new EnvGate($this->salt, $this->logger);
            $tokens = $envGate->process($tokens, $this->config);
        }

        $var = new VariableObfuscator($this->salt, $this->logger);
        $func = new FunctionObfuscator($this->salt, $this->logger, $this->symbols);
        $funcCall = new FunctionCallEncoder($this->logger);
        $cls = new ClassObfuscator($this->salt, $this->logger, $this->symbols);
        $num = new NumberEncoder($this->salt, $this->logger);
        $comment = new CommentRemover($this->logger);
        $dead = new DeadCodeInjector($this->salt, $this->logger);
        $stat = new StatHook($this->logger);
        $ws = new Whitespace($this->logger);

        $ctx = [];

        // v1.3.2 最外层变量内容编码：必须排在 string【之前】——字符串层会把字面量
        // 换成 base64_decode(...)，此后再也认不出"原始明文"，拼接也就无从下手。
        if ($this->config->get('var_pack')) {
            $packer = new TopVarPacker($this->salt, $this->logger);
            $tokens = $packer->process($tokens, $this->config);
        }

        $tokens = $var->process($tokens, $this->config);
        $tokens = $func->process($tokens, $this->config, $ctx);
        if ($isLast) {
            $tokens = $funcCall->process($tokens, $this->config, $ctx);
        }
        $tokens = $cls->process($tokens, $this->config, $ctx);

        // 函数型代码打散：把 echo/print/赋值这几类"无副作用"语句提取成顶层函数再原位调用。
        // 必须排在 var / func / class 之后 —— 这样提取出的形参与实参都是**已改名**的标识符，
        // 不会出现"函数体里旧名、调用点新名"的错位；分层路径由 funcsplit 层负责。
        if ($this->config->get('func_split')) {
            $fs = new FunctionSplitter($this->salt, $this->logger);
            $tokens = $fs->process($tokens, $this->config);
        }


        // 深度反AST：语句位 echo/print/return 的常量字面量改写为"累加器 + 恒等表达式"。
        // 须置于数字/字符串编码之前，才能命中原始裸常量（编码后字面量形态已变，无法识别）。
        if ($this->config->get('anti_ast')) {
            $antiAst = new AntiAst($this->salt, $this->logger);
            $tokens = $antiAst->process($tokens, $this->config);
        }

        // 第三阶段（token 级）：控制流 / GOTO 仅在最后一次重复执行
        if ($isLast) {
            $cf = new ControlFlowObfuscator($this->logger, $this->salt);
            $tokens = $cf->process($tokens, $this->config, true);
            $go = new GotoObfuscator($this->logger, $this->salt);
            $tokens = $go->process($tokens, $this->config, true);
        }

        $tokens = $num->process($tokens, $this->config);

        // 字符串编码：--str-xor 时改用运行时异或装配，否则走 base64 分段
        if ($isLast && $this->config->get('str_xor')) {
            $strXor = new StringRuntimeAssembler($this->salt, $this->logger);
            $tokens = $strXor->process($tokens, $this->config);
        } else {
            $str = new StringEncoder($this->salt, $this->logger);
            $tokens = $str->process($tokens, $this->config);
        }

        $tokens = $comment->process($tokens, $this->config);
        $tokens = $dead->process($tokens, $this->config);
        $tokens = $stat->process($tokens, $this->config);
        // 运行时垃圾指令（含执行缠结）：与 dead/stat 一致，由 junk_runtime flag 直接触发，
        // 旧管线（无 layers）走此分支；分层路径由 junk_runtime 层负责，两条路径互斥。
        if ($this->config->get('junk_runtime')) {
            $junk = new GeneralJunk($this->salt, $this->logger);
            $tokens = $junk->process($tokens, $this->config);
        }
        // 语义等价变换层（结构化改写：算术/布尔恒等、控制流等价），置于 Token 形态混淆之前
        if ($this->config->get('semantic')) {
            $sem = new SemanticRewriter($this->salt, $this->logger);
            $tokens = $sem->process($tokens, $this->config);
        }
        // Token 形态混淆置于末端：上游所有模块（含死代码）产出的关键字一并获得形态变换
        $tok = new TokenObfuscator($this->salt, $this->logger);
        $tokens = $tok->process($tokens, $this->config);
        $tokens = $ws->process($tokens, $this->config);

        return $this->emit($tokens);
    }

    /**
     * 将 token 数组重建为源码字符串，必要时在两个"词素"相邻处补一个空格，
     * 避免压缩/去空白后标识符粘连。
     * @param array<int,mixed> $tokens
     */
    private function emit(array $tokens): string
    {
        // 序言归一安全网：任何注入器把语句错插进 declare/namespace 序言区的，
        // 在 token 流出口统一搬回序言之后（否则产物 "namespace must be the very
        // first statement" 直接致命）。
        $tokens = DeclareHoist::normalizeTokens($tokens);
        $out = '';
        $prevChar = '';
        $prevTok = null;
        // 双引号插值串 / heredoc 体内【绝不能补空格】：那里每一个空白字符都是字符串内容。
        // tokenizer 把插值串切成语义片段（`"` T_VARIABLE T_VARIABLE T_ENCAPSED_AND_WHITESPACE `"`），
        // 片段之间本来没有空白，而 emit 的补空格规则看到「两个 wordy 相邻」
        // （`$i` 的尾字符 i 与 `$j` 的首字符 $）会插一个空格 —— `"$i$j"` 于是静默变成
        // `"$i $j"`：值多了一个空格，产物照样跑、只是输出错。故整段插值区间禁用补空格。
        $inString = false;
        foreach ($tokens as $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            if ($text === '') {
                continue;
            }
            $isQuote = is_string($tok) && $tok === '"';
            $isHdStart = is_array($tok) && $tok[0] === T_START_HEREDOC;
            $isHdEnd = is_array($tok) && $tok[0] === T_END_HEREDOC;
            if (!$inString && !$isQuote && !$isHdStart && $prevChar !== ''
                && $this->needsSpace($prevTok, $prevChar, $text, $tok)) {
                $out .= ' ';
            }
            $out .= $text;
            $prevChar = $text[strlen($text) - 1];
            $prevTok = $tok;
            if ($isQuote) {
                $inString = !$inString;
            } elseif ($isHdStart) {
                $inString = true;
            } elseif ($isHdEnd) {
                $inString = false;
            }
        }
        return $out;
    }

    private function needsSpace($prevTok, string $prevChar, string $text, $tok = null): bool
    {
        $wordy = fn (string $c) => $c !== '' && (ctype_alnum($c) || $c === '_' || $c === '$' || ord($c) >= 0x80);
        if ($wordy($prevChar) && $wordy($text[0])) {
            return true;
        }
        // 数字 token 后紧跟 '.' 会被词法器并成浮点字面量（`1 . 'a'` 压缩为
        // `1.'a'` → `1.` + `'a'` 语法错误）。Token 形态混淆的 true→!0 会产生
        // 新的 T_LNUMBER，同样落入该陷阱，必须补空格。
        if ($text[0] === '.' && is_array($prevTok)
            && in_array($prevTok[0], [T_LNUMBER, T_DNUMBER], true)) {
            return true;
        }
        // 词素单词后紧跟 `\` 起头的命名空间名（如 `new \stdClass()`）：压缩去空白后
        // 变成 `new\stdClass`，PHP 词法器误判为函数调用而报
        // "Call to undefined function new\stdClass()"，必须补空格。
        // 仅对【名字类 token】生效：字符串插值里的转义字面量（T_ENCAPSED_AND_WHITESPACE
        // 的 "\n" / "\t" / "\x41"）文本同样以反斜杠开头，但补空格会直接改掉字符串内容
        // （"$v\n" → "$v \n"），运行期输出就多了个空格——这是语义破坏，不是压缩需要。
        if ($wordy($prevChar) && $text[0] === '\\' && self::isNameToken($tok)) {
            return true;
        }
        // 注释 token 前必须断开：压缩会删光空白 token，若上一个字符是除号 `/`，
        // 与注释首字符拼成 `//`（行注释）或 `/*`（块注释起始），词法器按行注释处理，
        // 会把**同一物理行后面所有代码**吞进注释——连 heredoc 起始符 `<<<EOT` 一起吞掉，
        // 于是 EOT 体变成游离语句（典型报错 "unexpected token --"）。
        if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)
            && ($prevChar === '/' || $prevChar === '#')) {
            return true;
        }
        return false;
    }

    /** 是否为"名字类" token（命名空间名 / 类名 / 裸分隔符），用于判断补空格的必要性。 */
    private static function isNameToken($tok): bool
    {
        if (!is_array($tok)) {
            return false; // 裸字符 token（含字符串插值的裸 `"`、`\`）
        }
        $id = $tok[0];
        $types = [T_STRING, T_NS_SEPARATOR];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $c) {
            if (defined($c)) {
                $types[] = constant($c);
            }
        }
        return in_array($id, $types, true);
    }
}
