<?php
/**
 * 动态 VM 运行时生成器（RuntimeGenerator）
 *
 * 与旧版"一份固定的 runtime.php + 明文操作码"不同，本类在【每次混淆构建时】动态生成一份
 * 专属的 VM 解释器，核心性质：
 *
 *   1. 操作码编号随机化：每个文件把"逻辑操作码"映射到一组被打乱的随机编号（再叠加一个
 *      scramble 异或），因此两个文件的操作码数值完全不同 —— 特征库（按固定 1=ADD 之类）
 *      直接失效。
 *   2. 选择性发射：只有源码【真正用到】的操作码才会进入运行时；像 _PHPRUN 这种指令，源码
 *      不出现就根本不会生成它的 handler（与"其他指令也差不多"的要求一致）。
 *   3. 混淆分发：解释器循环以随机变量名编写，switch 的 case 顺序被打乱并注入诱饵 case，
 *      操作码以"被异或后的随机数字"作标签，源码里看不到任何 VmOp::ADD=10 这类明文。
 *   4. 字节码内联：程序以 gzip+base64(JSON) 形式内联，操作码数字藏在二进制串里。
 *
 * 此外提供 flattenSegment()：把一段线性指令【在编译层】重写为状态机（通用 JMP/JZ/JNZ +
 * 状态变量），不引入任何新的专用操作码 —— 满足"控制流混淆应在编译层做、而非新增指令"的要求。
 *
 * __VMRUN__ 会被 VirtualMachine 替换为拟真函数名，消除指纹。
 */

declare(strict_types=1);

require_once __DIR__ . '/../ShellBinding.php';
require_once __DIR__ . '/../Support/Utf8.php';

final class VmRuntimeGenerator
{
    private const ST_KEY = "\x00vm_st\x00";   // 平坦化状态变量（非法 PHP 变量名，绝不碰撞）
    private const FLATTEN_CAP = 220;           // 超过该指令数的段不做平坦化，避免 O(n^2) 失控

    private Salt $salt;
    private NameStyle $style;
    // P8 架构方向运行时开关（buildArtifact 入口统一写入）
    private bool $builtinReplace = false;   // arch_builtin_replace：natTbl 名编码
    private bool $morph = false;            // arch_morph_runtime：第二层派发 scramble
    // v1.2.8：VM 解释器本体用 Logic 恒等式混淆整数字面量（默认开；--no-vm-runtime-logic 关）
    private bool $vmRuntimeLogic = true;
    private string $natKey = '';            // natTbl 名编码密钥（盐派生）
    // VM 常量池加密（默认开）：PUSH_C 字面量抽入独立常量池、指令改索引引用，
    // 池以独立密钥（计数器模式 SHA-256 流）加密后 base64 内嵌，运行期解码。
    // 关时（--no-vm-cpool）退化为字面量内联，产物与旧行为一致。
    private bool $cpool = true;
    private bool $jit = true;               // VM JIT 友好模式：内联编码栈（默认开）
    // VM 符号密文化（默认开，v1.1.8）：程序容器内的**全部字符串**（类名 / 方法名 / 函数名 /
    // 变量名 / 属性名 / 常量名 / 异常表 kind-type-varName / 指令操作数里的符号串）以
    // 盐派生密钥加密落盘，运行期解包时还原。效果：即便攻击者从产物里提取出分片密钥并
    // 解开字节码容器，`strings` 也读不到任何符号名——只剩一坨密文。
    // 密钥独立于分片密钥（vm-chunk-*）与常量池密钥（vm-cpool），单点提取互不影响。
    private bool $symbols = true;
    private string $symKey = '';           // VM 符号密文密钥（盐派生）
    // v1.1.8 容器格式随机化：二进制容器的【类型标记字节】原本是固定序列
    // （TAG_NULL=0 / TAG_INT=1 / TAG_STR=2 / TAG_BOOL=3 / TAG_FLT=4 / TAG_SEG=5），
    // 构成容器格式的固定指纹——通用解容器脚本按这组常量即可直接套用。
    // 现把 6 个语义标记映射到【每次构建都不同】的随机字节（按源文件内容派生），
    // 打包与解包两侧共用同一张映射表，语义完全不变，但容器格式逐构建不同。
    private array $tagMap = [];            // 语义 TAG => 实际写入的字节
    private array $tagUnmap = [];          // 实际字节 => 语义 TAG（构建期读回用）
    // VM 内反调试（默认随 probe 开启）：在解释器 dispatch 循环内每 N 条指令复检一次调试器/
    // hook 扩展，命中不显式 exit，而是把污染因子混入 opcode 解码 → 指令流静默错乱、提前
    // 结束，比入口序章一次性探针更难定位与 patch。--no-vm-inloop / inloop=0 关闭。
    private bool $probeInloop = true;
    // VM 高级环境自检（脱壳独立执行检测，默认关，仅混淆器显式开启）：解释器初始化时校验
    // 外壳绑定标记（混淆器在最外层定义的盐派生常量）。标记缺失/不匹配即视为「VM 被抠出独立
    // 运行」——把盐派生污染因子混入 opcode 解码，指令流静默错乱、提前结束，无可见 exit。
    // 仅由 Obfuscator 在 vm 开启且 vm_selfcheck 开启时显式传 selfcheck=1，避免裸产物测试误伤。
    private bool $vmSelfCheck = false;
    // v1.2.0 动态 ISA 计划：按本次构建的 salt 派生「参数化 opcode 编号 / 族内 sub-id /
    // case 排列」。编译端 rewriteProgram 与运行期 paramFamilyBody 共用同一个实例。
    private VmIsa $isa;
    // v1.2.5 指令集加速：超级指令定义（superOp => [[子op, 操作数个数], ...]）。
    // 由 VmSuperIsa::plan() 在「常量池加密后、remap 前」产出，caseBody 据此内联展开子指令。
    private array $supers = [];
    // v1.2.6 字节码拆解：同一语义 opcode 的「等价物理码」池。
    // logical => [物理码, ...]。每条指令按出现序轮转取一个，于是字节码里
    // 同一个语义（如 PUSH_V）会以多个不同 opcode 出现；运行期每个别名各有独立
    // case 标签与同构 handler，但派发仍是一次 jt 哈希查找 —— 零额外开销。
    private array $aliasCodes = [];
    private int $isaSplit = 1;
    // v1.2.6 解释器本体混淆：常量形态重写 + 不可达伪逻辑
    private VmRuntimeMorpher $vmMorpher;

    public function __construct(?Salt $salt = null)
    {
        $this->salt = $salt ?? new Salt(bin2hex(random_bytes(8)));
        $this->style = new NameStyle($this->salt);
        // VmIsa 的类常量依赖 VmOp，且加载顺序不能假定（本文件常先于 Vm/ 下其它文件被 require）
        if (!class_exists(VmOp::class, false)) {
            require_once __DIR__ . '/Op.php';
        }
        if (!class_exists(VmIsa::class, false)) {
            require_once __DIR__ . '/VmIsa.php';
        }
        if (!class_exists(VmSuperIsa::class, false)) {
            require_once __DIR__ . '/VmSuperIsa.php';
        }
        if (!class_exists(VmRuntimeMorpher::class, false)) {
            require_once __DIR__ . '/VmRuntimeMorpher.php';
        }
        $this->vmMorpher = new VmRuntimeMorpher($this->salt);
        $this->isa = new VmIsa($this->salt);
    }

    /** 调试/测试用：最近一次构建实际生效的超级指令定义 */
    public function superDefs(): array
    {
        return $this->supers;
    }

    /** 仅用于调试：查看当前 salt 派生出的映射，不影响产物 */
    public function getSalt(): Salt
    {
        return $this->salt;
    }

    /**
     * 编译源码并返回自包含产物（完整 PHP 文件源码）。
     *
     * @param array<string,mixed> $opts 选项：flatten(bool 默认 false)、stateMachine(bool)、
     *   chunks(int 分片数)、baseDir(string include 解析基目录)、curFile(string 主文件路径，供 __DIR__)、
     *   moduleDir(string ModuleLinker 清单目录，P6；空=不启用)
     * @return array{php:string,program:array,used:array,mapping:array<int,int>,includes:array<int,string>,linker:array{hits:array,skips:array}}
     */
    public function buildArtifact(string $source, array $opts = []): array
    {
        $this->supers = [];
        $this->aliasCodes = [];
        $this->isaSplit = max(1, min(4, (int) ($opts['isaSplit'] ?? 1)));
        $flatten = $opts['flatten'] ?? false;
        $stateMachine = $opts['stateMachine'] ?? false;
        $nChunks = (int) ($opts['chunks'] ?? 3);
        $baseDir = (string) ($opts['baseDir'] ?? '');
        $curFile = (string) ($opts['curFile'] ?? '');
        $moduleDir = (string) ($opts['moduleDir'] ?? '');
        // —— P8 各架构方向开关（默认全关，不回退既有行为）——
        $keychain       = (bool) ($opts['keychain'] ?? false);         // arch_key_chain
        $builtinReplace = (bool) ($opts['builtinReplace'] ?? false);   // arch_builtin_replace
        $morph          = (bool) ($opts['morph'] ?? false);            // arch_morph_runtime
        $fakeFog        = (int) ($opts['fakeFog'] ?? 0);               // arch_fake_fog
        $probe          = (int) ($opts['probe'] ?? 0);                 // arch_probe_matrix
        // 供 emitRuntimeBody/packProgram 读取（natTbl 编码 / 第二层 scramble / 常量池加密）
        $this->builtinReplace = $builtinReplace;
        $this->morph          = $morph;
        // VM 常量池加密开关（默认开；--no-vm-cpool 关）
        $this->cpool          = (bool) ($opts['cpool'] ?? true);
        // v1.2.8：VM 解释器本体 Logic 恒等式混淆（默认开；--no-vm-runtime-logic 关）
        $this->vmRuntimeLogic = (bool) ($opts['vmRuntimeLogic'] ?? true);
        $this->vmMorpher->setLogicExpr($this->vmRuntimeLogic);
        // VM JIT 友好模式（默认开）：解释器以可被 OPcache 追踪 JIT 编译的【内联栈】形式发射——
        // 编码逻辑直接内联进压栈闭包（去掉 MCENC 嵌套闭包调用，每次压栈省一层调用开销），
        // 整段解释器是一个平坦大函数，OPcache tracing-JIT 能整体追踪编译。
        // false 回退旧闭包栈（MCENC 闭包 + MCPUSH 调用它），最大兼容。
        $jit = (bool) ($opts['jit'] ?? true);
        $this->jit = $jit;
        // VM 内反调试：显式 inloop 优先；未指定时随 probe>0 自动开启（high/max/ultra 均 probe>0）。
        if (array_key_exists('inloop', $opts)) {
            $this->probeInloop = (bool) $opts['inloop'];
        } else {
            $this->probeInloop = $probe > 0;
        }
        // VM 高级环境自检（脱壳独立执行检测）：仅混淆器显式传 selfcheck=1 时开启。
        $this->vmSelfCheck = (bool) ($opts['selfcheck'] ?? false);
        // natTbl 名编码密钥：盐派生（空盐时仍为确定性值，仅用于"非常量明文"，非保密）
        $this->natKey         = $this->salt->derive('vm-natkey', 64);
        // VM 符号密文密钥（v1.1.8）：与 natKey / cpoolKey / 分片密钥完全独立派生。
        // **按源文件内容派生**（而非全局一把）：密钥不跨文件复用——攻击者从 A 产物里
        // 提取到的符号密钥解不开 B 产物，批量解密整站产物的做法失效。
        // symbols 关时（--no-vm-symbols）退化为旧行为（符号明文入容器），产物逐字节等价。
        $this->symKey         = $this->salt->derive('vm-symkey:' . substr(sha1($source), 0, 16), 64);
        $this->symbols       = (bool) ($opts['symbols'] ?? true);
        // 容器格式随机化：类型标记字节映射（按源文件内容派生，密钥不跨文件复用）
        $this->initTagMap($source);
        // include/require 解析：构建期静态求值可达的文件编入嵌入表；
        // 计划（有序）注入编译器，编译期按遇到顺序消费。
        $resolver = new IncludeResolver();
        $resolver->setMainFile($curFile);
        if (!empty($opts['preservedRealClasses']) || !empty($opts['allowExternalTraits'])) {
            $resolver->setNativeTypeIncludes(true);
        }
        $plan = $resolver->scan($source, $baseDir, $curFile);
        $compiler = new VmCompiler();
        $compiler->setIncludePlan($plan);
        $compiler->setSourceContext($curFile, $baseDir);
        $compiler->setRuntimeMagicPaths(true);
        if (!empty($opts['externalFuncSigs']) && is_array($opts['externalFuncSigs'])) {
            $compiler->addExternalFunctionSignatures($opts['externalFuncSigs']);
        }
        if (!empty($opts['preservedRealClasses']) && is_array($opts['preservedRealClasses'])) {
            $compiler->setPreservedRealSymbols($opts['preservedRealClasses']);
        } elseif (!empty($opts['allowExternalTraits'])) {
            $compiler->setAllowExternalTraits(true);
        }
        // PHP 语义：被包含文件声明的函数全局可见。嵌入段（构建期 include）的函数是
        // VM 字节码函数，主程序调用点若分流到 CALL_NATIVE 会在运行期致命（真实
        // PHP 函数表里没有它）——把嵌入段的顶层函数名预登记进主编译器，强制走 CALL。
        $knownFns = [];
        foreach ($resolver->embeds() as $e) {
            foreach (array_keys($e['funcs']) as $fn) {
                $knownFns[$fn] = true;
            }
        }
        if ($knownFns !== []) {
            $compiler->addKnownFunctions(array_keys($knownFns));
        }
        // —— P6: ModuleLinker 模块链接（设计文档 §6）——
        // 源码调用位命中清单的函数 → 模块 PHP 代码编译进同一 Program（函数表/类表
        // 合并 + 别名重写），产物中无模块路径、无 include 指令，只有普通 CALL。
        // 模块内的 include 复用主 resolver：嵌入 id 直接落在主程序 id 空间。
        $linker = null;
        $linked = [];   // matchedName => linkModule 返回值（非 null）
        $matches = [];  // matchedName => spec（块外可见，供下方原生兜底内嵌）
        if ($moduleDir !== '' && is_dir($moduleDir)) {
            if (!class_exists(ModuleLinker::class, false)) {
                require_once __DIR__ . '/ModuleLinker.php';
            }
            $linker = new ModuleLinker();
            $linker->loadDir($moduleDir);
            $matches = $linker->matchSource($source);
            $mainTopFns = $this->scanTopLevelFunctionNames($source);
            // 传递式链接：以主源码命中点为种子，递归链接被引用到的其他模块
            // （依赖优先编译），保证跨模块调用走 CALL 而非运行期致命的 CALL_NATIVE。
            $linked = $linker->linkModules($matches, $resolver, $mainTopFns);
            // 命中的调用点改走 CALL（VM 函数表），由合并后的别名表承接
            if ($linked !== []) {
                $compiler->addKnownFunctions(array_keys($linked));
            }
        }
        $program = $compiler->compile($source);

        // 合并被包含文件的符号表（PHP 中 include 的函数/类本就是全局可见的）。
        // 冲突时主程序优先（主程序顶层声明先于任何 include 执行）。
        $program['embeds'] = [];
        $program['srcBase'] = $baseDir;
        // 原生函数名表（name => idx）：先灌入主编译器分配序，再把 embed 段的
        // CALL_NATIVE 操作数按各自子表重映射进来（保证全程序 idx 唯一一致）。
        $natTbl = [];
        $natAdd = static function (string $n) use (&$natTbl): int {
            if (!isset($natTbl[$n])) {
                $natTbl[$n] = count($natTbl);
            }
            return $natTbl[$n];
        };
        $mainNat = $compiler->natTbl();
        asort($mainNat); // 按 idx（分配序）灌入，保持主段操作数不变
        foreach (array_keys($mainNat) as $n) {
            $natAdd($n);
        }
        // 把一段指令里的 CALL_NATIVE 操作数从子表编号重映射到主表
        $remapNat = function (array &$seg, array $subNat) use (&$natTbl, $natAdd): void {
            foreach ($seg as &$ins) {
                if (is_array($ins) && ($ins[0] ?? 0) === VmOp::CALL_NATIVE) {
                    $old = (int) ($ins[1] ?? 0);
                    $name = '';
                    foreach ($subNat as $sn => $si) {
                        if ($si === $old) { $name = (string) $sn; break; }
                    }
                    if ($name !== '') {
                        $ins[1] = $natAdd($name);
                    }
                }
            }
            unset($ins);
        };
        foreach ($resolver->embeds() as $e) {
            $subNat = $e['natTbl'] ?? [];
            $program['embeds'][] = $e['seg'];
            // 嵌入段自身与其函数/类/参数段内的 CALL_NATIVE 全部重映射
            $remapNat($program['embeds'][count($program['embeds']) - 1], $subNat);
            foreach ($e['funcs'] as $n => $s) {
                if (!isset($program['funcs'][$n])) {
                    $program['funcs'][$n] = $s;
                    $remapNat($program['funcs'][$n], $subNat);
                }
            }
            foreach ($e['funcParams'] as $n => $sp) {
                if (!isset($program['funcParams'][$n])) {
                    $program['funcParams'][$n] = $sp;
                }
            }
            foreach ($e['classes'] as $cn => $cls) {
                if (!isset($program['classes'][$cn])) {
                    $program['classes'][$cn] = $cls;
                    // 类方法内的 CALL_NATIVE 同样是子表编号，一并重映射
                    foreach ($cls['methods'] as $mn => $mc) {
                        $remapNat($program['classes'][$cn]['methods'][$mn], $subNat);
                    }
                }
            }
            foreach ($e['classParams'] as $cn => $sp) {
                if (!isset($program['classParams'][$cn])) {
                    $program['classParams'][$cn] = $sp;
                }
            }
            foreach (($e['classParents'] ?? []) as $cn => $parent) {
                if (!isset($program['classParents'][$cn])) {
                    $program['classParents'][$cn] = $parent;
                }
            }
            foreach (($e['classImpl'] ?? []) as $cn => $ifaces) {
                if (!isset($program['classImpl'][$cn])) {
                    $program['classImpl'][$cn] = $ifaces;
                }
            }
            if (!empty($e['globals'])) {
                $program['globals'] = array_values(array_unique(array_merge($program['globals'], $e['globals'])));
            }
        }
        // 嵌入段的异常表（顶层 try/catch）：与 seg 同序并入 embedET，供 INCLUDE_EMBED 运行期透传
        $program['embedET'] = [];
        foreach ($resolver->embeds() as $e) {
            $program['embedET'][] = $e['mainET'] ?? [];
        }
        // —— P6: 合并已链接模块的符号表（函数/类按别名注册，主程序优先）——
        // 模块的 include 嵌入段已由上面的统一循环按原始名并入（PHP 全局函数语义）；
        // 模块自身的顶层函数则按 sha256 别名注册，字节码里不出现模块原始函数名。
        if ($linked !== []) {
            foreach ($linked as $lm) {
                $subNat = $lm['natTbl'];
                foreach ($lm['funcs'] as $fn => $code) {
                    $alias = $lm['aliases'][$fn];
                    if (!isset($program['funcs'][$alias])) {
                        $program['funcs'][$alias] = $code;
                        $remapNat($program['funcs'][$alias], $subNat);
                        if (isset($lm['funcParams'][$fn])) {
                            $program['funcParams'][$alias] = $lm['funcParams'][$fn];
                        }
                    }
                }
                foreach ($lm['classes'] as $cn => $cls) {
                    if (!isset($program['classes'][$cn])) {
                        $program['classes'][$cn] = $cls;
                        foreach ($cls['methods'] as $mn => $mc) {
                            $remapNat($program['classes'][$cn]['methods'][$mn], $subNat);
                        }
                        if (isset($lm['classParams'][$cn])) {
                            $program['classParams'][$cn] = $lm['classParams'][$cn];
                        }
                        if (isset($lm['classParents'][$cn])) {
                            $program['classParents'][$cn] = $lm['classParents'][$cn];
                        }
                        if (isset($lm['classImpl'][$cn])) {
                            $program['classImpl'][$cn] = $lm['classImpl'][$cn];
                        }
                    }
                }
                if (!empty($lm['globals'])) {
                    $program['globals'] = array_values(array_unique(array_merge($program['globals'], $lm['globals'])));
                }
            }
            // 调用点重写：命中名/模块原始函数名 → 别名（CALL 操作数；
            // HOF 字符串回调不在重写范围——边界场景，见文档说明）。
            // 已存在于 funcs 的原始名（主程序/嵌入段定义）不重写——主程序优先。
            $renameMap = $linker->renameMap($linked);
            foreach (array_keys($renameMap) as $orig) {
                if (isset($program['funcs'][$orig])) {
                    unset($renameMap[$orig]);
                }
            }
            if ($renameMap !== []) {
                $this->renameCallTargets($program, $renameMap);
            }
        }
        $program['natTbl'] = $natTbl;

        // —— 生成器标记（必须在任何"移动指令位置"的变换之前：junk/flatten/stateMachine 一律
        // 跳过带标记的段，保证 GEN_HEAD 恒在下标 0）——
        $this->markGenerators($program);

        // —— VM opcode 组合执行（combo）：把单 opcode 拆成等价多指令序列，打破 1:1 映射，抗反编译 ——
        // 在 flatten/stateMachine/ISA 精简之前注入：展开后的 NEG/ADD/DUP/EQ/PUSH_C 会一并被平坦化
        // 与 ISA 收口（ADD→BINOP 等），组合痕迹被进一步打散。combo=0（默认）不展开。
        $combo = (int) ($opts['combo'] ?? 0);
        if ($combo > 0) {
            if (!class_exists(VmCombo::class, false)) {
                require_once __DIR__ . '/VmCombo.php';
            }
            (new VmCombo($this->salt))->inject($program, $combo);
        }

        // —— P7: VM 字节码级无用字节码覆盖（VmBytecodeJunk）——
        // 在合并完所有段之后、collectUsed/remap/控制流平坦化之前注入：这些 opcode 会被
        // 纳入"已用操作码集合"（分配随机编号 + 生成 handler），并被随后的 flatten/stateMachine
        // 进一步打散。junk=0（默认）时不注入。
        $junkCount = (int) ($opts['junk'] ?? 0);
        if ($junkCount > 0) {
            if (!class_exists(VmBytecodeJunk::class, false)) {
                require_once __DIR__ . '/VmBytecodeJunk.php';
            }
            (new VmBytecodeJunk($this->salt))->inject($program, $junkCount);
        }

        // 控制流平坦化（flatten）与状态机混淆（stateMachine）互斥：状态机是更激进的独立层，
        // 在基本块划分之上进一步做状态 ID 随机化 + 诱饵状态，二者取其一即可。
        if ($stateMachine) {
            $this->stateMachineProgram($program);
        } elseif ($flatten) {
            $this->flattenProgram($program);
        }

        // —— P8 arch_fake_fog：诱饵函数（永不调用，栈平衡无副作用）——
        // 在 flatten/stateMachine 之后、collectUsed 之前注入：诱饵段的 opcode 会被纳入
        // "已用操作码集合"（分配随机编号 + 生成 handler），使真实 opcode 集合被淹没，
        // 静态分析难以从 handler 集合反推源码实际用到的指令。fakeFog=0（默认）不注入。
        if ($fakeFog > 0) {
            if (!class_exists(VmFakeFog::class, false)) {
                require_once __DIR__ . '/VmFakeFog.php';
            }
            (new VmFakeFog($this->salt))->inject($program, $fakeFog);
        }

        // —— ISA 动态收口（v1.2.0，见 src/Vm/VmIsa.php）：本次构建的计划由 salt 派生，
        // 参数化 opcode 编号 / 族内 sub-id / case 排列逐构建不同，且覆盖全部可执行段。
        // 指令条数不变（[ADD] -> [参数化码, subId]），故放在 flatten + fakeFog 之后
        // 也绝不破坏相对跳转偏移。真实码 + VmBytecodeJunk + VmFakeFog 三类来源一并收口。
        $this->isa->rewriteProgram($program);

        $used = $this->collectUsed($program);
        $mapping = $this->assignCodes($used);
        // —— VM 常量池加密：PUSH_C 字面量抽入独立常量池（指令改索引引用）——
        // 必须放在 remap() 之前：remap 会把 ins[0] 原地改写为随机操作码编号，
        // 之后再按 VmOp::PUSH_C 匹配将一无所获。本步只改 PUSH_C 的操作数（值→索引），
        // 与 remap 改操作码互不相干；也不改变指令条数与顺序，平坦化分发序章里的
        // [PUSH_C 块号] 同样入池——handler 取池值，语义不变，相对跳转偏移不受影响。
        // junk/flatten/stateMachine/ISA 均只读操作码与跳转偏移，在本步之前已完成。
        $poolEnc = null;
        if ($this->cpool) {
            $poolEnc = $this->cpoolEncrypt($this->extractConstPool($program));
        }
        // —— 指令集加速（v1.2.5 引入，v1.2.11 改为真删占位）——
        // 把高频指令组折叠成一条新 ISA 指令：[superOp, 子指令操作数平铺]，被吸收的
        // 子指令**从段里删除**，段随之变短。VmSuperIsa 同步重算段内所有相对跳转偏移
        // 与异常表 exTab 的三个绝对 pc（跳转目标 / 异常表端点作为"不可跨越"位置，
        // 合并绝不横跨它们，因此映射一定精确）。
        // 必须是最后一个改段结构的步骤：其后只剩 remap（改 opcode 编号）与打包，
        // 二者都不依赖索引，故收缩段长不会让任何位置信息失真。
        // 必须放在常量池加密【之后】：此时 PUSH_C 的操作数已是池索引，超级指令直接沿用，
        // 不必让常量池抽取逻辑认识超指令结构。新增 opcode 需要重新分配编号，故重跑一次
        // collectUsed/assignCodes（remap 尚未执行，重分配完全安全）。
        $superMax = (int) ($opts['superIsa'] ?? 0);
        if ($superMax > 0) {
            $si = new VmSuperIsa($this->salt);
            $si->plan($program, $superMax);
            if ($si->defs() !== []) {
                $this->supers = $si->defs();
                $used = $this->collectUsed($program);
                $mapping = $this->assignCodes($used);
            }
        }
        // —— v1.2.6 字节码拆解：给每个语义 opcode 造若干「功能完全相同」的等价 ISA ——
        // 必须放在最后一次 assignCodes 之后：super 指令会重分配全部物理码。
        $this->buildAliasCodes($mapping);
        $this->remap($program, $mapping);

        $body = $this->emitRuntimeBody($mapping);
        // 二进制容器（varint + 操作数类型标记）+ gzip + 分片独立加密
        $blob = gzencode($this->packProgram($program), 9);
        // P8 arch_key_chain：分片密钥改为哈希链（k0=master seed，ki=sha256(k[i-1]‖i)），
        // 运行期顺序派生——静态提取单点密钥无法还原其它分片。默认关（每片独立派生）。
        $enc = $this->encryptChunks($blob, $nChunks, $keychain);
        $chunksPhp = var_export(array_map('base64_encode', $enc['chunks']), true);
        $keysPhp = var_export(array_map('base64_encode', $enc['keys']), true);
        $pVar = $body['pVar'];
        $runVar = $body['runVar'];

        $decodeHelpers = $this->bytecodeHelpersTemplate();
        // v1.1.8 符号密文密钥注入：符号密文化开启时写入真实密钥；关闭时写空串——
        // $___val___ 见到空密钥即「原样返回」，行为与 v1.1.7 逐字节等价。
        $decodeHelpers = str_replace(
            'AWA_SYMKEY_PLACEHOLDER',
            $this->symbols ? base64_encode($this->symKey) : '',
            $decodeHelpers
        );
        // v1.1.8 容器格式随机化：注入「实际字节 => 语义 TAG」映射表（逐构建不同）。
        $decodeHelpers = str_replace(
            'AWA_TAGMAP_PLACEHOLDER',
            var_export($this->tagUnmap, true),
            $decodeHelpers
        );
        if ($keychain) {
            // 链式解码：keys 仅存 master seed，逐片推进 k=sha256(k‖i)
            $decodePrologue = '$___CHUNKS___=' . $chunksPhp . ';'
                . '$___KEYS___=' . $keysPhp . ';'
                . '$___K___=base64_decode($___KEYS___[0]);$___RAW___=\'\';'
                . 'foreach($___CHUNKS___ as $___I___=>$___C___){$___RAW___.=$___XOR___(base64_decode($___C___),$___K___);$___K___=hash(\'sha256\',$___K___.\':\'.$___I___,true);}'
                . '$' . $pVar . '=$___UNPACK___(gzdecode($___RAW___));';
        } else {
            $decodePrologue = '$___CHUNKS___=' . $chunksPhp . ';'
                . '$___KEYS___=' . $keysPhp . ';'
                . '$___RAW___=\'\';'
                . 'foreach($___CHUNKS___ as $___I___=>$___C___){$___RAW___.=$___XOR___(base64_decode($___C___),base64_decode($___KEYS___[$___I___]));}'
                . '$' . $pVar . '=$___UNPACK___(gzdecode($___RAW___));';
        }

        // —— VM 常量池解密序章（cpool 开时）——
        // 独立于分片密钥：静态提取 $___KEYS___ 只能还原指令流，常量池另有其钥。
        // 计数模式下 $___CPX___ 与构建端 cpoolEncrypt() 同算法（sha256(k‖i) 流）。
        if ($poolEnc !== null) {
            $decodePrologue .= $this->cpoolDecodePhp($poolEnc, (string) $body['cpoolVar']);
        }

        // —— P8 arch_probe_matrix：反调试 / 反篡改探针序章 ——
        // 在解码序章之后、解释器定义之前注入：探针自包含（不依赖 $P），正常运行全部为假
        // （无副作用）；一旦命中（调试器/回溯过深/字节码被改）即静默 exit。probe=0 不注入。
        $probePrelude = '';
        if ($probe > 0) {
            if (!class_exists(VmProbeMatrix::class, false)) {
                require_once __DIR__ . '/VmProbeMatrix.php';
            }
            // crc 期望值：对压缩后的字节码 blob 取 crc32，与盐派生整数异或后内嵌
            $expectCrc = (crc32($blob) ^ ($this->salt->deriveInt('vm-probe-crc', 1, PHP_INT_MAX)));
            $probePrelude = (new VmProbeMatrix($this->salt))->build($probe, $expectCrc, $this->salt->deriveInt('vm-probe-crc', 1, PHP_INT_MAX));
        }

        // P6 兜底：匹配但未被 VM 内联的模块（replace=false / 链接失败）以原生源码形式
        // 内嵌产物顶层，保证调用走 CALL_NATIVE 时函数仍存在（产物自包含，不致命）。
        // 同模块被多个名命中（如 match_regex 同时命中 rx_tag/rx_wrap）只内嵌一次。
        $inlineNative = [];
        if ($moduleDir !== '' && is_dir($moduleDir)) {
            foreach ($matches as $mname => $spec) {
                if (isset($linked[$mname])) {
                    continue;   // 已成功内联为 VM 字节码，无需原生兜底
                }
                $specName = (string) $spec['name'];
                if (isset($inlineNative[$specName])) {
                    continue;
                }
                $src = $linker->inlineSource($spec);
                if ($src !== null && $src !== '') {
                    $inlineNative[$specName] = $src;
                }
            }
        }
        $nativePre = $inlineNative !== [] ? implode("\n", $inlineNative) . "\n" : '';

        // CLI 主脚本的 $argv / $argc 是普通全局变量（非超全局），VM 在函数作用域内执行，
        // 不播种就取不到——命令行工具/定时任务里 `$argv[1]` 恒为 null，会跑错分支。
        $argvSeed = '$__vmv=[];'
            . 'if(array_key_exists(\'argv\',$GLOBALS)){'
            . '$__vmv[\'$argv\']=$GLOBALS[\'argv\'];'
            . '$__vmv[\'$argc\']=array_key_exists(\'argc\',$GLOBALS)?$GLOBALS[\'argc\']:count((array)$GLOBALS[\'argv\']);'
            . '}';

        $php = "<?php\n" . $nativePre . "(function(){\n"
            . $decodeHelpers . "\n"
            . $decodePrologue . "\n"
            . $probePrelude . "\n"
            . $body['php'] . "\n"
            . $argvSeed . '$' . $runVar . '($' . $pVar . "['main'],\$__vmv,null,[],true,\$".$pVar."['mainET']??null);\n"
            . "})();\n";

        return [
            'php'      => $php,
            'program'  => $program,
            'used'     => $used,
            'mapping'  => $mapping,
            'includes' => $resolver->warnings(),
            'linker'   => [
                'hits'  => $linker !== null ? $linker->hits() : [],
                'skips' => $linker !== null ? $linker->skips() : [],
            ],
        ];
    }

    /**
     * P6：把 Program 内所有 CALL 操作数按重写表换成目标名（模块函数别名化）。
     * 覆盖 main / funcs / classes.methods / embeds 各段；嵌套段结构在本阶段
     * （flatten/stateMachine 之前）尚未产生，线性遍历即可。
     *
     * @param array<string,mixed> $program
     * @param array<string,string> $map 原名 => 新名
     */
    private function renameCallTargets(array &$program, array $map): void
    {
        $walk = static function (array &$seg) use ($map): void {
            foreach ($seg as &$ins) {
                if (is_array($ins) && ($ins[0] ?? 0) === VmOp::CALL
                    && isset($ins[1]) && is_string($ins[1]) && isset($map[$ins[1]])) {
                    $ins[1] = $map[$ins[1]];
                }
            }
            unset($ins);
        };
        $walk($program['main']);
        foreach ($program['funcs'] as &$fc) {
            $walk($fc);
        }
        unset($fc);
        foreach ($program['classes'] as &$cls) {
            foreach ($cls['methods'] as &$mc) {
                $walk($mc);
            }
            unset($mc);
        }
        unset($cls);
        foreach ($program['embeds'] as &$es) {
            $walk($es);
        }
        unset($es);
    }

    /**
     * P6：扫描主程序顶层函数声明名（供模块代码跨单元调用时路由到 CALL 而非
     * CALL_NATIVE——与嵌入段函数预登记同一思路）。
     *
     * @return array<string,true>
     */
    private function scanTopLevelFunctionNames(string $source): array
    {
        $names = [];
        $toks = Parser::tokenize('<?php ' . $source);
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if (!is_array($t) || $t[0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_STRING) {
                $names[(string) $toks[$j][1]] = true;
            }
        }
        return $names;
    }

    /**
     * 直接执行并返回标准输出（供测试 / 校验使用）。
     */
    public function execute(string $source, array $opts = []): string
    {
        $art = $this->buildArtifact($source, $opts)['php'];
        $tmp = tempnam(sys_get_temp_dir(), 'vmar') . '.php';
        file_put_contents($tmp, $art);
        ob_start();
        (static function () use ($tmp): void {
            require $tmp;
        })();
        $out = (string) ob_get_clean();
        @unlink($tmp);
        return $out;
    }

    // ============================================================
    //  操作码随机化 + 选择性发射
    // ============================================================

    /** @return array<int,int> 逻辑操作码集合 */
    private function collectUsed(array $program): array
    {
        $used = [];
        $visit = function (array $seg) use (&$used): void {
            foreach ($seg as $ins) {
                if (is_array($ins) && isset($ins[0])) {
                    $used[$ins[0]] = true;
                }
            }
        };
        $visit($program['main'] ?? []);
        foreach ($program['funcs'] ?? [] as $seg) {
            $visit($seg);
        }
        // include 嵌入段同样是可执行字节码，必须参与操作码收集
        foreach ($program['embeds'] ?? [] as $seg) {
            $visit($seg);
        }
        // 函数/方法参数默认值段也是可执行小段（调用前补齐时运行），必须参与操作码收集
        foreach ($program['funcParams'] ?? [] as $spec) {
            foreach ($spec as $p) {
                if (is_array($p[1] ?? null)) {
                    $visit($p[1]);
                }
            }
        }
        foreach ($program['classParams'] ?? [] as $specs) {
            foreach ($specs as $spec) {
                foreach ($spec as $p) {
                    if (is_array($p[1] ?? null)) {
                        $visit($p[1]);
                    }
                }
            }
        }
        foreach ($program['classes'] ?? [] as $cls) {
            foreach (($cls['props'] ?? []) as $def) {
                if (is_array($def)) {
                    $visit($def);
                }
            }
            foreach (($cls['consts'] ?? []) as $cseg) {
                if (is_array($cseg)) {
                    $visit($cseg);
                }
            }
            foreach (($cls['methods'] ?? []) as $seg) {
                $visit($seg);
            }
        }
        return array_keys($used);
    }

    /** 把已用逻辑操作码映射到随机编号（打乱 + 与 scramble 异或由调用方处理） */
    private function assignCodes(array $used): array
    {
        $pool = range(1, 250);
        $pool = $this->salt->shuffle($pool, 'vm-opcodes');
        $mapping = [];
        foreach (array_values($used) as $i => $logical) {
            $mapping[$logical] = $pool[$i];
        }
        return $mapping;
    }

    /**
     * v1.2.6 字节码拆解：为语义 opcode 造等价物理码。
     *
     * 原始物理码占 1..250；别名取自 251..2047 的洗牌池，与任何原始码都不冲突
     * （XOR 是双射，故派发键也不会撞车）。别名码仍是普通 varint，序列化协议不变。
     * 被运行期按【操作码字面量】判别的指令必须排除：目前只有 GEN_HEAD（生成器
     * 段首标记）——给它们造别名会让字面量判别失效或纯属浪费。
     * （v1.2.11 起超级指令不再用 NOP 占位，NOP 已无生成点，仍一并排除以兼容旧产物。）
     *
     * @param array<int,int> $mapping 逻辑 => 主物理码
     */
    private function buildAliasCodes(array $mapping): void
    {
        $this->aliasCodes = [];
        if ($this->isaSplit < 2) {
            return;
        }
        $eligible = [];
        foreach (array_keys($mapping) as $logical) {
            if ($logical === VmOp::GEN_HEAD || $logical === VmOp::NOP) {
                continue;
            }
            $eligible[] = (int) $logical;
        }
        if ($eligible === []) {
            return;
        }
        // 别名数随分裂强度走：2→1 个别名（共 2 形态），3→2，4→3。
        // 上限 384 个别名码，避免超大程序把 jt / case 表撑得过长（体积与构建耗时）。
        $extra = $this->isaSplit - 1;
        $budget = min(384, count($eligible) * $extra);
        $pool = $this->salt->shuffle(range(251, 2047), 'vm-isa-alias-' . $this->isaSplit);
        $p = 0;
        // 按 salt 洗牌分配名额，使「哪些 opcode 被拆、拆几片」逐构建不同；
        // 但每个 eligible 至少 1 个别名，保证效果稳定可预期。
        $order = $this->salt->shuffle($eligible, 'vm-isa-alias-order');
        $quota = [];
        foreach ($eligible as $logical) {
            $quota[$logical] = 1;
        }
        $left = $budget - count($eligible);
        if ($left > 0) {
            foreach ($order as $logical) {
                if ($left <= 0) {
                    break;
                }
                if ($quota[$logical] < $extra) {
                    $quota[$logical]++;
                    $left--;
                }
            }
        }
        foreach ($eligible as $logical) {
            $codes = [$mapping[$logical]];
            for ($k = 1; $k <= $quota[$logical]; $k++) {
                $codes[] = $pool[$p++];
            }
            $this->aliasCodes[$logical] = $codes;
        }
    }

    /** @param array<int,int> $mapping */
    private function remap(array &$program, array $mapping): void
    {
        $counter = 0;
        $re = function (array &$seg) use ($mapping, &$counter): void {
            foreach ($seg as &$ins) {
                if (is_array($ins) && isset($ins[0]) && isset($mapping[$ins[0]])) {
                    $logical = (int) $ins[0];
                    $codes = $this->aliasCodes[$logical] ?? null;
                    if ($codes !== null && count($codes) > 1) {
                        // 逐条轮转：相邻的同语义指令拿到不同别名，静态统计里
                        // 同一个 PUSH_V 看起来像好几条独立指令。
                        $ins[0] = $codes[$counter++ % count($codes)];
                    } else {
                        $ins[0] = $mapping[$logical];
                    }
                }
            }
            unset($ins);
        };
        $re($program['main']);
        foreach ($program['funcs'] as &$seg) {
            $re($seg);
        }
        unset($seg);
        // include 嵌入段（被包含文件编译产物）同样需要重映射操作码
        if (isset($program['embeds']) && is_array($program['embeds'])) {
            foreach ($program['embeds'] as &$seg) {
                if (is_array($seg)) {
                    $re($seg);
                }
            }
            unset($seg);
        }
        // 参数默认值段同样需要重映射操作码（运行期经 $___PAD___ 执行）。
        // 注意：不能用 `?? []` 做引用 foreach—— coalesce 结果是副本，修改写不回 program。
        if (isset($program['funcParams']) && is_array($program['funcParams'])) {
            foreach ($program['funcParams'] as &$spec) {
                foreach ($spec as &$p) {
                    if (is_array($p[1] ?? null)) {
                        $re($p[1]);
                    }
                }
                unset($p);
            }
            unset($spec);
        }
        if (isset($program['classParams']) && is_array($program['classParams'])) {
            foreach ($program['classParams'] as &$specs) {
                foreach ($specs as &$spec) {
                    foreach ($spec as &$p) {
                        if (is_array($p[1] ?? null)) {
                            $re($p[1]);
                        }
                    }
                    unset($p);
                }
                unset($spec);
            }
            unset($specs);
        }
        foreach ($program['classes'] as &$cls) {
            // 属性默认值也是可运行的小段（NEW 时执行），必须一并重映射。
            // 注意：必须用引用取 props，否则 ($cls['props'] ?? []) 会生成临时副本，修改无法回写。
            if (isset($cls['props'])) {
                foreach ($cls['props'] as &$seg) {
                    if (is_array($seg)) {
                        $re($seg);
                    }
                }
                unset($seg);
            }
            if (isset($cls['consts'])) {
                foreach ($cls['consts'] as &$seg) {
                    if (is_array($seg)) {
                        $re($seg);
                    }
                }
                unset($seg);
            }
            foreach ($cls['methods'] as &$seg) {
                $re($seg);
            }
            unset($seg);
        }
        unset($cls);
    }

    // ============================================================
    //  运行时体生成（随机变量名 + 打乱 case + 诱饵）
    // ============================================================

    /** @param array<int,int> $mapping 逻辑 => 随机编号 */
    private function emitRuntimeBody(array $mapping): array
    {
        $scramble = $this->salt->deriveInt('vm-scramble', 1, 250);
        // P8 arch_morph_runtime：第二层派发 scramble（morph 开时启用；关时为 0，等于无操作，
        // 默认产物与旧行为逐字节等价）。它与第一层 scramble 相互独立，使每构建的"派发数学"不同。
        $scramble2 = $this->morph ? $this->salt->deriveInt('vm-scramble2', 1, 250) : 0;
        $nm = $this->genNames();

        // 跳转表：每个逻辑操作码分配一个"随机 case 标签"，并以 (随机编号 ^ scramble ^ scramble2)
        // 为键建立 opcode -> 标签 的映射。分发时先查表再 switch，彻底打散"编号=标签"的规律。
        $caseLabel = [];
        $jt = [];
        foreach ($mapping as $logical => $code) {
            $eff = $code ^ $scramble ^ $scramble2;              // 运行期派发键
            $cl = ($logical * 100003 + $this->salt->deriveInt('jmpt-' . $logical, 1, 100000)) ^ $scramble2;
            $caseLabel[$logical] = $cl;
            $jt[$eff] = $cl;
        }
        $labelSet = array_fill_keys(array_values($caseLabel), true);

        // —— v1.2.6 字节码拆解：每个等价物理 opcode 一个独立 case 标签 ——
        // 关键：同一语义的多个 case 标签【共用一份 handler 体】（`case A: case B: body`），
        // 而不是复制多份。这样字节码里确实出现了多个功能相同的 ISA 且都在被使用，
        // 但生成的 PHP 代码量几乎不变、I-cache 压力不变 —— 实测运行期损耗落在噪声内。
        // 静态上看到的是 N 个不同 opcode + N 个不同 case 标签共用一段 handler。
        $caseGroups = [];
        foreach (array_keys($mapping) as $logical) {
            $caseGroups[(int) $logical][] = $caseLabel[$logical];
        }
        foreach ($this->aliasCodes as $logical => $codes) {
            if (!isset($caseLabel[$logical])) {
                continue;
            }
            $cnt = count($codes);
            for ($k = 1; $k < $cnt; $k++) {
                $ac = (int) $codes[$k];
                $eff = $ac ^ $scramble ^ $scramble2;
                $cl = ($ac * 100003 + $this->salt->deriveInt('vm-alias-cl-' . $ac, 1, 100000)) ^ $scramble2;
                while (isset($labelSet[$cl])) {
                    $cl++;
                }
                $labelSet[$cl] = true;
                $jt[$eff] = $cl;
                $caseGroups[$logical][] = $cl;
            }
        }

        // 生成 case（同一语义的多标签共用一份 handler；顺序打乱 + 诱饵）
        $cases = [];
        foreach ($caseGroups as $logical => $labels) {
            $head = '';
            foreach ($labels as $l) {
                $head .= 'case ' . $l . ': ';
            }
            $cases[] = $head . $this->caseBody((int) $logical) . ' break;';
        }
        // 诱饵 case：随机标签，保证不与真实标签撞车
        $decoyLabelPool = [];
        $guard = 0;
        while (count($decoyLabelPool) < 32 && $guard < 200) {
            $d = $this->salt->deriveInt('vm-decoy-l' . $guard, 1, 999999);
            $guard++;
            if (!isset($labelSet[$d])) {
                $labelSet[$d] = true;
                $decoyLabelPool[] = $d;
            }
        }
        $decoyLabelPool = $this->salt->shuffle($decoyLabelPool, 'vm-decoyl');
        $decoyCount = min(4 + $this->salt->deriveInt('vm-decoync', 0, 4), count($decoyLabelPool));
        for ($i = 0; $i < $decoyCount; $i++) {
            $cases[] = 'case ' . $decoyLabelPool[$i] . ': break;';
        }
        $cases = $this->salt->shuffle($cases, 'vm-cases');
        $switch = implode("\n", $cases) . "\n";

        $template = $this->runtimeTemplate();
        $runtime = str_replace('___SWITCH___', $switch, $template);
        // 操作数栈引导块：按 JIT 模式注入「内联编码栈」或「旧闭包栈」（见 stackBootstrap）。
        // 必须在 strtr 占位符替换之前注入——引导块内使用 ___STACK___ 等占位符，需与
        // 整段模板一同被随机化，否则与后续 MCPOP/MCPEEK 闭包引用的栈变量名脱节。
        $runtime = str_replace('/*___MCBOOT___*/', $this->stackBootstrap($this->jit), $runtime);
        // VM 内反调试：dispatch 循环内周期性探针（命中污染 opcode 解码）。必须在 strtr 前注入，
        // 块内的 ___PRB___ / ___PZ___ 占位符需与整段模板一同随机化。
        $runtime = str_replace('___INLOOP_PROBE___', $this->probeInloop ? $this->inLoopProbe() : '', $runtime);
        // VM 高级环境自检（脱壳独立执行检测）：把「外壳绑定标记校验」注入到取指循环之前。
        // 占位符在 strtr 前替换，块内 ___PZ0___ 占位符与整段模板一同随机化。
        $runtime = str_replace('/*___SELFCHECK___*/', $this->selfCheckInit(), $runtime);
        // v1.2.6 解释器本体混淆：不可达伪逻辑（必须在占位符替换前注入）
        $runtime = str_replace('/*___MORPH___*/', $this->vmMorpher->fakeBlocks(), $runtime);
        $runtime = strtr($runtime, $this->placeholderMap($nm, $scramble, $jt));
        // GEN_HEAD 的【重映射后】操作码编号：RUN 入口靠它识别生成器段。
        // 必须在 remap 之后取 mapping 值——段内操作数已是随机编号，写死常量会永不命中。
        $runtime = str_replace('___GENHEADOP___', (string) ($mapping[VmOp::GEN_HEAD] ?? 0), $runtime);

        // —— VM 常量池加密：把常量池变量纳入 $___RUN___ 闭包的 use 列表 ——
        // $___RUN___ 是按值捕获的闭包，handler 内引用 $___CPOOL___ 若不在此登记，
        // 运行期将是未定义变量（PHP 8 警告 + 取到 null）。解码序章在运行时定义
        // 之前执行，捕获时机无误。
        if ($this->cpool) {
            $runtime = str_replace(
                'use(&$' . $nm['run'] . ',',
                'use(&$' . $nm['run'] . ',$' . $nm['cpool'] . ',',
                $runtime
            );
        }

        // —— P8 arch_builtin_replace：natTbl 名运行时解码注入 ——
        // packProgram 已把 natTbl 名盐化编码；这里在 $___CALLFN___ 定义前插入密钥 + 解码闭包，
        // 并把取名字的那一处包一层解码。仅 builtinReplace 开时注入，默认产物不含任何额外代码。
        if ($this->builtinReplace) {
            $natVar = $this->genName('natkey');
            $ndecVar = $this->genName('ndec');
            $keyB64 = base64_encode($this->natKey);
            $defs = '$' . $natVar . "=base64_decode('" . $keyB64 . "');"
                . '$' . $ndecVar . '=function($s)use($' . $natVar . '){$d=base64_decode($s);if($d===false){return $s;}'
                . '$r=\'\';for($j=0,$n=strlen($d);$j<$n;$j++){$r.=chr(ord($d[$j])^ord($' . $natVar
                . '[$j%strlen($' . $natVar . ')]));}return $r;};';
            // 在 $___CALLFN___ 定义前插入密钥 + 解码闭包
            $marker = '$' . $nm['callFn'] . '=function($idx,$args)use(';
            $pos = strpos($runtime, $marker);
            if ($pos !== false) {
                $runtime = substr($runtime, 0, $pos) . $defs . substr($runtime, $pos);
            }
            // CALLFN 是闭包：必须把解码器纳入其 use 列表，否则闭包内看不到外层 $ndecVar
            $runtime = str_replace('$idx,$args)use(', '$idx,$args)use($' . $ndecVar . ',', $runtime);
            // natTbl 名唯一取值点（CALLFN 内）包一层解码
            $runtime = str_replace('(string)$nt[$idx]', '(string)$' . $ndecVar . '((string)$nt[$idx])', $runtime);
        }

        // v1.2.6：常量形态重写（十六进制 / \xHH）；全为编译期等值变换，运行期零成本。
        $runtime = $this->vmMorpher->tokenMorph($runtime);
        return [
            'php'      => $runtime,
            'pVar'     => $nm['P'],
            'runVar'   => $nm['run'],
            'cpoolVar' => $nm['cpool'],
        ];
    }

    /** @return array<string,string> role => php 变量名（不含 $，在占位符替换时统一加 $） */
    private function genNames(): array
    {
        $g = fn (string $label): string => $this->genName($label);
        $raw = [
            'stack'   => $g('stack'),
            'pc'      => $g('pc'),
            'vars'    => $g('vars'),
            'this'    => $g('this'),
            'ins'     => $g('ins'),
            'ret'     => $g('ret'),
            'retSet'  => $g('retSet'),
            'op'      => $g('op'),
            'n'       => $g('n'),
            'init'    => $g('init'),
            'code'    => $g('code'),
            'idxGet'  => $g('idxGet'),
            'propGet' => $g('propGet'),
            'propSet' => $g('propSet'),
            'newObj'  => $g('newObj'),
            'callFunc' => $g('callFunc'),
            'callMethod' => $g('callMethod'),
            'vmcb'    => $g('vmcb'),
            'pathGet' => $g('pathGet'),
            'run'     => $g('run'),
            'meta'    => $g('meta'),
            'P'       => $g('P'),
            'gframe'  => $g('gframe'),
            'isG'     => $g('isG'),
            'emptyV'  => $g('emptyV'),
            'incTrack' => $g('incTrack'),
            'isNap'   => $g('isNap'),
            'iRetV'   => $g('iRetV'),
            'iKey'    => $g('iKey'),
            'iVal'    => $g('iVal'),
            'iNm'     => $g('iNm'),
            'iPth'    => $g('iPth'),
            'cpool'   => $g('cpool'),
            'callFn'  => $g('callFn'),
            'inc'     => $g('inc'),
            'div'     => $g('div'),
            'mod'     => $g('mod'),
            'toStr'   => $g('toStr'),
            'instOf'  => $g('instOf'),
            'cco'     => $g('cco'),
            'mo'      => $g('mo'),
            'calledCls' => $g('calledCls'),
            'prb'     => $g('prb'),
            'pz'      => $g('pz'),
            'pz0'     => $g('pz0'),   // VM 自检污染因子（init 期写入，脱壳独立执行时非零）
            'fcc'     => $g('fcc'),
        ];
        // 去重：极少数情况下 salt 派生可能撞名，这里追加 Unicode 数字直至唯一
        $seen = [];
        $out = [];
        $suffix = 0;
        foreach ($raw as $role => $name) {
            while (isset($seen[$name])) {
                $name .= self::uniDigit($suffix % 10);
                $suffix++;
            }
            $seen[$name] = true;
            $out[$role] = $name;
        }
        return $out;
    }

    /**
     * 生成"非标准化"的 PHP 变量名：首字符与后续字符均取自 Unicode 字母表（CJK 等）。
     * PHP 词法仅要求变量名首字符为"字母"（含 0x80–0xFF 的 UTF-8 字节），因此 CJK
     * 等 Unicode 字符是合法的变量名，且对人类/正则都极不友好（可读性与可搜性大幅降低）。
     */
    private const CJK_MIN = 0x4E00;   // CJK 统一表意文字起
    private const CJK_MAX = 0x9FFF;   // 约 2 万个可用码点
    private const UNI_DIGITS = '零一二三四五六七八九';

    /**
     * 取 Unicode 数字字符（按【字符】而非按字节）。
     *
     * 注意：UNI_DIGITS 是多字节 UTF-8 字符串，用 `$str[$i]` 取的是**单个字节**，
     * 拼进标识符会截断字符 → 产物出现非法 UTF-8 → php -l 直接报
     * "syntax error, unexpected variable"（并让逐层壳自保护整层回滚）。
     * 必须按【码点】切（见 Utf8::charAt），不能用 $str[$i]。
     */
    private static function uniDigit(int $i): string
    {
        $c = Utf8::charAt(self::UNI_DIGITS, max(0, $i) % 10);
        return $c === '' ? '零' : $c;
    }

    private function uniChar(string $label): string
    {
        $cp = $this->salt->deriveInt($label, self::CJK_MIN, self::CJK_MAX);
        return Utf8::chrOr($cp, '变');
    }

    private function genName(string $label): string
    {
        $first = $this->uniChar($label . '|c');
        $n = 3 + $this->salt->deriveInt($label . '|n', 0, 6);
        $name = $first;
        for ($i = 0; $i < $n; $i++) {
            // 适当混入 Unicode 数字，进一步破坏"字母+数字"的可预测结构
            if ($this->salt->deriveInt($label . '|d' . $i, 0, 3) === 0) {
                $name .= self::uniDigit($this->salt->deriveInt($label . '|dn' . $i, 0, 9));
            } else {
                $name .= $this->uniChar($label . '|r' . $i);
            }
        }
        return $name;
    }

    /** @param array<string,string> $nm @return array<string,string> */
    private function placeholderMap(array $nm, int $scramble, array $jt): array
    {
        return [
            '___STACK___'    => $nm['stack'],
            '___PC___'       => $nm['pc'],
            '___VARS___'     => $nm['vars'],
            '___THIS___'     => $nm['this'],
            '___INS___'      => $nm['ins'],
            '___RET___'      => $nm['ret'],
            '___RETSET___'   => $nm['retSet'],
            '___OP___'       => $nm['op'],
            '___JT___'       => $this->genName('jt'),   // 派发临时变量（随机化，消除固定指纹）
            '___N___'        => $nm['n'],
            '___INIT___'     => $nm['init'],
            '___CODE___'     => $nm['code'],
            '___IDXGET___'   => $nm['idxGet'],
            '___PROPGET___'  => $nm['propGet'],
            '___PROPSET___'  => $nm['propSet'],
            '___NEWOBJ___'   => $nm['newObj'],
            '___CALLFUNC___' => $nm['callFunc'],
            '___CALLMETHOD___' => $nm['callMethod'],
            '___VMCB___'     => $nm['vmcb'],
            '___FCC___'      => $nm['fcc'],
            '___PATHGET___'  => $nm['pathGet'],
            '___RUN___'      => $nm['run'],
            '___META___'     => $nm['meta'],
            '___P___'        => $nm['P'],
            '___GFRAME___'   => $nm['gframe'],
            '___ISG___'      => $nm['isG'],
            '___SCRAMBLE___' => (string) $scramble,
            // 第二层 scramble：必须与 emitRuntimeBody 中 jt 键 / case 标签所用值一致
            '___SCRAMBLE2___' => $this->morph ? (string) $this->salt->deriveInt('vm-scramble2', 1, 250) : '0',
            '___JTARR___'    => var_export($jt, true),
            '___EMPTYV___'   => $nm['emptyV'],
            '___INCTRACK___' => $nm['incTrack'],
            '___ISNAP___'    => $nm['isNap'],
            '___IRETV___'    => $nm['iRetV'],
            '___IKEY___'     => $nm['iKey'],
            '___IVAL___'     => $nm['iVal'],
            '___INM___'      => $nm['iNm'],
            '___IPTH___'     => $nm['iPth'],
            '___CALLFN___'   => $nm['callFn'],
            '___CPOOL___'    => $nm['cpool'],
            '___INC___'      => $nm['inc'],
            '___DIV___'      => $nm['div'],
            '___MOD___'      => $nm['mod'],
            '___TOSTR___'    => $nm['toStr'],
            '___INSTOF___'   => $nm['instOf'],
            '___CCO___'      => $nm['cco'],
            '___MO___'       => $nm['mo'],
            // called-class 栈（LSB）：跨闭包共享（CALLMETHOD/NEWOBJ/VMCB/RUN/CALLFN
            // 均按引用捕获），必须经占位符随机化——声明与各捕获点名字一致。
            '___CALLEDCLS___' => $nm['calledCls'],
            // VM 内反调试：探针计数器与污染因子（随机化，避免固定指纹）
            '___PRB___'      => $nm['prb'],
            '___PZ___'       => $nm['pz'],
            '___PZ0___'      => $nm['pz0'],
            '___TFWD___'    => $this->genName('t-fwd'),
            // —— handler 内部临时变量占位符（Task：裸名消歧）——
            // 背景：EVAL_STMT/INCLUDE_RT 桥接会把用户变量以【引用】导出到运行期
            // 函数作用域（$$name = &帧槽）。若 handler 内部使用裸名临时变量
            // （$a/$b/$v/$k/...），其赋值会沿引用链【穿透覆写用户帧变量】——
            // 例如 BINOP 的 $b=array_pop(...) 会把用户 $b 改成栈顶值。
            // 全部 handler 临时量统一改为 ___T?___ 占位符，经本表替换为随机
            // 中文变量名（用户程序不可能声明同名变量，杜绝覆写穿透）。
            // 注意：过滤名单中的字符串字面量（'___ES___' 等）也随占位符一同
            // 替换，替换后与变量名精确匹配——EVAL_STMT diff 靠它跳过桥接内部量。
            '___TA___'   => $this->genName('t-a'),
            '___TB___'   => $this->genName('t-b'),
            '___TV___'   => $this->genName('t-v'),
            '___TK___'   => $this->genName('t-k'),
            '___TC___'   => $this->genName('t-c'),
            '___TO___'   => $this->genName('t-o'),
            '___TOLD___' => $this->genName('t-old'),
            '___TARR___' => $this->genName('t-arr'),
            '___TI___'   => $this->genName('t-i'),
            '___TRN___'  => $this->genName('t-rn'),
            '___TPAIRS___' => $this->genName('t-pairs'),
            '___TP___'   => $this->genName('t-p'),
            '___TFN___'  => $this->genName('t-fn'),
            '___TM___'   => $this->genName('t-m'),
            '___TOBJ___' => $this->genName('t-obj'),
            '___TCLS___' => $this->genName('t-cls'),
            '___TMO___'  => $this->genName('t-mo'),
            '___TSP___'  => $this->genName('t-sp'),
            '___TREFS___' => $this->genName('t-refs'),
            '___TR___'   => $this->genName('t-r'),
            '___TMM___'  => $this->genName('t-mm'),
            '___TPR___'  => $this->genName('t-pr'),
            '___TCO___'  => $this->genName('t-co'),
            '___TCS___'  => $this->genName('t-cs'),
            '___TRP___'  => $this->genName('t-rp'),
            '___TPS___'  => $this->genName('t-ps'),
            '___TPN___'  => $this->genName('t-pn'),
            '___TNK___'  => $this->genName('t-nk'),
            '___TKEYS___' => $this->genName('t-keys'),
            '___TFOUND___' => $this->genName('t-found'),
            '___TREF___' => $this->genName('t-ref'),
            '___TOK___'  => $this->genName('t-ok'),
            '___TLK___'  => $this->genName('t-lk'),
            '___TARGC___' => $this->genName('t-argc'),
            '___TARGS___' => $this->genName('t-args'),
            '___TG___'   => $this->genName('t-g'),
            '___TDN___'  => $this->genName('t-dn'),
            '___TSN___'  => $this->genName('t-sn'),
            '___TBN___'  => $this->genName('t-bn'),
            '___TAK___'  => $this->genName('t-ak'),
            '___TRM___'  => $this->genName('t-rm'),
            '___TCODE2___' => $this->genName('t-code2'),
            '___TE___'   => $this->genName('t-e'),
            '___TFL___'  => $this->genName('t-fl'),
            '___TCAND___' => $this->genName('t-cand'),
            '___TN___'   => $this->genName('t-n'),
            '___ES___'   => $this->genName('t-es'),
            '___EOBJ___' => $this->genName('t-eobj'),
            '___ESCOPE___' => $this->genName('t-escope'),
            '___ESCCLS___' => $this->genName('t-esccls'),
        ];
    }

    /**
     * 运行时模板（nowdoc，不插值）。___SWITCH___ 处注入生成的 case 串，
     * 其余 ___X___ 占位符在 placeholderMap 中替换为随机变量名 / scramble。
     */
    private function runtimeTemplate(): string
    {
        return <<<'TPL'
$___META___='__vm_cls__';
$___IDXGET___=function($arr,$k){if(is_array($arr)){return $arr[$k]??null;}if(is_string($arr)){if(!is_int($k)&&!(is_string($k)&&preg_match('/^-?\d+$/',$k))){return null;}$k=(int)$k;$___IL___=strlen($arr);if($k<0){$k+=$___IL___;}return ($k>=0&&$k<$___IL___)?$arr[$k]:null;}if(is_object($arr)){return $arr->$k??null;}return null;};
$___PROPGET___=function($obj,$p)use($___META___){if(is_object($obj)){if(isset($obj->$___META___)){return $obj->$p??null;}static $___PGC___=[];$___pc___=get_class($obj);if(!isset($___PGC___[$___pc___])){$___PGC___[$___pc___]=(new \ReflectionClass($___pc___))->isInternal()?(static function($o,$k){return $o->$k??null;}):Closure::bind(static function($o,$k){return $o->$k??null;},null,$___pc___);}return ($___PGC___[$___pc___])($obj,$p);}if(is_array($obj)){return $obj[$p]??null;}return null;};
$___PROPSET___=function($obj,$p,$v)use($___META___){if(is_object($obj)){if(isset($obj->$___META___)){$obj->$p=$v;return;}static $___PSC___=[];$___sc___=get_class($obj);if(!isset($___PSC___[$___sc___])){$___PSC___[$___sc___]=(new \ReflectionClass($___sc___))->isInternal()?(static function($o,$k,$vv){$o->$k=$vv;}):Closure::bind(static function($o,$k,$vv){$o->$k=$vv;},null,$___sc___);}($___PSC___[$___sc___])($obj,$p,$v);return;}if(is_array($obj)){$obj[$p]=$v;return;}};
$___PATHGET___=function(&$vars,$name,$keys,&$found){
    if($name==='$GLOBALS'){$v=$GLOBALS;}elseif(!array_key_exists($name,$vars)){$found=false;return null;}else{$v=$vars[$name];}
    foreach($keys as $k){
        if(is_array($v)){if(!array_key_exists($k,$v)){$found=false;return null;}$v=$v[$k];}
        elseif(is_object($v)){
            static $___PGIC___=[];$___pgc___=get_class($v);
            if(!isset($___PGIC___[$___pgc___])){$___PGIC___[$___pgc___]=(new \ReflectionClass($___pgc___))->isInternal()?(static function($o,$k){return isset($o->$k)?[1,$o->$k]:null;}):\Closure::bind(static function($o,$k){return isset($o->$k)?[1,$o->$k]:null;},null,$___pgc___);}
            $___pgv___=($___PGIC___[$___pgc___])($v,$k);if($___pgv___===null){$found=false;return null;}$v=$___pgv___[1];
        }
        elseif(is_string($v)){if(!is_int($k)&&!(is_string($k)&&preg_match('/^-?\d+$/',$k))){$found=false;return null;}$k=(int)$k;$___PL___=strlen($v);if($k<0){$k+=$___PL___;}if($k<0||$k>=$___PL___){$found=false;return null;}$v=$v[$k];}
        else{$found=false;return null;}
    }
    $found=true;return $v;
};
$___PAD___=function($spec,$args)use(&$___RUN___){$n=count($spec);if($n>0&&(($spec[$n-1][2]??0)&2)){$f=$n-1;$fl=false;for($i=0;$i<$f;$i++){if(array_key_exists($i,$args)){continue;}$d=$spec[$i][1];$___EMPTYV___=[];$args[$i]=($d===null)?null:$___RUN___($d,$___EMPTYV___,null,[]);$fl=true;}if($fl){ksort($args);}$rest=array_slice($args,$f);$args=array_slice($args,0,$f);$args[]=array_values($rest);return $args;}$fl=false;for($i=0;$i<$n;$i++){if(array_key_exists($i,$args)){continue;}$d=$spec[$i][1];$___EMPTYV___=[];$args[$i]=($d===null)?null:$___RUN___($d,$___EMPTYV___,null,[]);$fl=true;}if($fl){ksort($args);}return $args;};
$___FLAT___=function($args){foreach($args as $x){if(is_array($x)&&($x[0]??'')==='__vmspread__'){$f=[];foreach($args as $y){if(is_array($y)&&($y[0]??'')==='__vmspread__'){foreach((array)($y[1]??[]) as $k=>$e){$f[]=is_int($k)?$e:['__vmnamed__',$k,$e];}}else{$f[]=$y;}}return $f;}}return $args;};
$___REORDER___=function($args,$spec){$has=false;foreach($args as $x){if(is_array($x)&&($x[0]??'')==='__vmnamed__'){$has=true;break;}}if(!$has){return $args;}$out=[];$named=[];foreach($args as $x){if(is_array($x)&&($x[0]??'')==='__vmnamed__'){$named[(string)$x[1]]=$x[2];}else{$out[]=$x;}}if($spec!==null){foreach($spec as $i=>$sp){$pn=ltrim((string)$sp[0],'$');if(array_key_exists($pn,$named)){$out[$i]=$named[$pn];unset($named[$pn]);}}if($named!==[]){throw new \Error('Unknown named parameter $'.array_key_first($named));}}else{foreach($named as $k=>$v){$out[$k]=$v;}}return $out;};
$___BINDARGS___=function($args,$spec,&$cv=null)use($___FLAT___,$___REORDER___){$args=$___FLAT___($args);$args=$___REORDER___($args,$spec);$refs=[];if($spec!==null){foreach($args as $i=>$a){if(!is_array($a)||($a[0]??'')!=='__vmref__'){continue;}$cvar=(string)$a[1];if(((int)($spec[$i][2]??0))&1){$refs[$i]=[$cvar,(string)$spec[$i][0]];$args[$i]=($cv!==null&&array_key_exists($cvar,$cv))?$cv[$cvar]:null;}else{$args[$i]=$a[2]??null;}}}else{foreach($args as $i=>$a){if(is_array($a)&&($a[0]??'')==='__vmref__'){$args[$i]=$a[2]??null;}}}return [$args,$refs];};
$___BINDNATIVE___=function($args,$rm,&$cv=null)use($___FLAT___,$___REORDER___){$args=$___FLAT___($args);$args=$___REORDER___($args,null);foreach($args as $i=>$a){if(!is_array($a)||($a[0]??'')!=='__vmref__'){continue;}if(is_int($i)&&(($rm>>$i)&1)&&$cv!==null){$n=(string)$a[1];if(!array_key_exists($n,$cv)){$cv[$n]=null;}$args[$i]=&$cv[$n];}else{$args[$i]=$a[2]??null;}}return $args;};
$___MO___=function($cls,$m)use($___P___){$c=$cls;$guard=0;while(is_string($c)&&$c!==''&&$guard++<64){if(!isset($___P___['classes'][$c])&&($___p___=strrpos($c,'\\'))!==false){$___s___=substr($c,$___p___+1);if(isset($___P___['classes'][$___s___])){$c=$___s___;}}if(!isset($___P___['classes'][$c])){break;}if(isset($___P___['classes'][$c]['methods'][$m])){return $c;}$c=$___P___['classParents'][$c]??null;}return null;};
// 类名解析：编译期已按 namespace + use 别名补全为首选 FQN；此处再按 PHP 的
// 「命名空间内找不到就去全局找」回退语义补一次，避免 `new Exception()` 这类
// 全局类在 app\ 命名空间下被补成 app\Exception 后找不到。
$___RCLS___=function($c)use($___P___){if(!is_string($c)||$c===''){return $c;}if(class_exists($c)||interface_exists($c)||isset($___P___['classes'][$c])){return $c;}$p=strrpos($c,'\\');if($p===false){return $c;}$s=substr($c,$p+1);if(class_exists($s)||interface_exists($s)||isset($___P___['classes'][$s])){return $s;}return $c;};
// 实参引用修正：调用【真实 PHP 方法】时，by-ref 形参必须收到引用容器，否则 PHP 直接
// 抛 "Argument #1 must be passed by reference, value given"（call_user_func_array
// 传的是数组元素，天然是值）。这里把 PUSH_REF 句柄（['__vmref__',帧槽名,值]）绑成
// 调用方帧槽的真实引用——写穿回帧变量表，与 PHP 的 by-ref 语义一致；
// 其余 by-ref 位置（非变量实参）退回"临时引用容器"，保证调用不致命。
$___FIXREF___=function(&$args,$cls,$m,&$vars)use($___BINDARGS___){$___mk___=false;foreach($args as $___a4___){if(is_array($___a4___)&&(($___a4___[0]??'')==='__vmspread__'||($___a4___[0]??'')==='__vmnamed__')){$___mk___=true;break;}}if($___mk___){[$args,]=$___BINDARGS___($args,null,$vars);}foreach($args as $___i4___=>$___a4___){if(is_array($___a4___)&&($___a4___[0]??'')==='__vmref__'){$args[$___i4___]=&$vars[(string)$___a4___[1]];}}static $___RK___=[];$___k4___=is_string($cls)?$cls.'::'.$m:'';if($___k4___!==''){if(!isset($___RK___[$___k4___])){$___o4___=[];try{$___rf4___=new \ReflectionMethod($cls,$m);foreach($___rf4___->getParameters() as $___j4___=>$___p4___){if($___p4___->isPassedByReference()){$___o4___[]=$___j4___;}}}catch(\Throwable $___e4___){}$___RK___[$___k4___]=$___o4___;}$___h4___=[];foreach($___RK___[$___k4___] as $___i4___){if(array_key_exists($___i4___,$args)&&\ReflectionReference::fromArrayElement($args,$___i4___)===null){$___h4___[$___i4___]=$args[$___i4___];$args[$___i4___]=&$___h4___[$___i4___];}}}return $args;};
// called-class 栈（static:: 延迟静态绑定）：与 runtime.php 参考运行期同语义。
// VM 方法/静态调用执行期间压入「本次调用的 called class」；类操作数为
// "\x00lsb:FB" 标记（static::）时按栈顶解析（栈空回退 FB）；"\x00fwd:FB"
// （self::/parent:: 方法转发）表示查找类为 FB 但 called class 保持栈顶。
// 必须定义于所有捕获它的闭包之前（CALLMETHOD/NEWOBJ/VMCB/RUN/CALLFN）。
$___CALLEDCLS___=[];
$___CALLMETHOD___=function($obj,$m,$args,&$cv=null)use(&$___RUN___,$___P___,$___META___,$___MO___,&$___PAD___,$___BINDARGS___,$___FIXREF___,&$___CALLEDCLS___){if(is_object($obj)&&isset($obj->$___META___)&&is_string($obj->$___META___)){$mo=$___MO___($obj->$___META___,$m);if($mo!==null){$sp=$___P___['classParams'][$mo][$m]??[];[$args,$refs]=$___BINDARGS___($args,$sp,$cv);$args=$___PAD___($sp,$args);$___EMPTYV___=['$this'=>$obj];$___CALLEDCLS___[]=$obj->$___META___;try{$r=$___RUN___($___P___['classes'][$mo]['methods'][$m],$___EMPTYV___,$obj,$args,false,$___P___['classET'][$mo][$m] ?? null);}finally{array_pop($___CALLEDCLS___);}foreach($refs as $i=>$mm){if($cv!==null&&array_key_exists($mm[1],$___EMPTYV___)){$cv[$mm[0]]=$___EMPTYV___[$mm[1]];}}return $r;}$mmo=$___MO___($obj->$___META___,'__call');if($mmo!==null){$msp=$___P___['classParams'][$mmo]['__call']??[];$margs=$___PAD___($msp,[$m,$args]);$___EMPTYV___=['$this'=>$obj];$___CALLEDCLS___[]=$obj->$___META___;try{return $___RUN___($___P___['classes'][$mmo]['methods']['__call'],$___EMPTYV___,$obj,$margs,false,$___P___['classET'][$mmo]['__call'] ?? null);}finally{array_pop($___CALLEDCLS___);}}}if(is_object($obj)&&(method_exists($obj,$m)||method_exists($obj,'__call'))){if($cv===null){$cv=[];}$args=$___FIXREF___($args,get_class($obj),method_exists($obj,$m)?(string)$m:'__call',$cv);if(method_exists($obj,$m)){$___RM___=new \ReflectionMethod($obj,$m);$___RM___->setAccessible(true);return $___RM___->isStatic()?$___RM___->invokeArgs(null,$args):$___RM___->invokeArgs($obj,$args);}$___RM___=new \ReflectionMethod($obj,'__call');$___RM___->setAccessible(true);return $___RM___->invokeArgs($obj,[$m,$args]);}return null;};
$___TOSTR___=function($v)use(&$___TOSTR___,$___P___,$___META___,&$___CALLMETHOD___){if(is_object($v)){if(isset($v->$___META___)&&is_string($v->$___META___)&&isset($___P___['classes'][$v->$___META___]['methods']['__toString'])){$r=$___CALLMETHOD___($v,'__toString',[]);if(!is_string($r)){throw new \TypeError('__toString() must return a string value');}return $r;}}if(is_array($v)){return 'Array';}return (string)$v;};
$___INSTOF___=function($v,$cls)use($___P___,$___META___){if(is_object($v)){if(isset($v->$___META___)&&is_string($v->$___META___)){$c=$v->$___META___;$guard=0;while(is_string($c)&&$c!==''&&$guard++<64){if($c===$cls){return true;}if(isset($___P___['classImpl'][$c][$cls])){return true;}$c=$___P___['classParents'][$c]??null;}return false;}}return $v instanceof $cls;};
$___CCO___=function($cls,$name)use($___P___){$c=$cls;$guard=0;while(is_string($c)&&$c!==''&&$guard++<64&&isset($___P___['classes'][$c])){if(array_key_exists($name,$___P___['classes'][$c]['consts']??[])){return $c;}foreach(array_keys($___P___['classImpl'][$c]??[]) as $if){if(isset($___P___['classes'][$if])&&array_key_exists($name,$___P___['classes'][$if]['consts']??[])){return $if;}}$c=$___P___['classParents'][$c]??null;}return null;};
$___VMCB___=function($cb)use(&$___RUN___,$___P___,$___META___,&$___CALLMETHOD___,&$___PAD___,&$___CALLEDCLS___){if(is_string($cb)&&!isset($___P___['funcs'][$cb])){$___NSCB___=ltrim($cb,'\\');$___NSSP___=strrpos($___NSCB___,'\\');if(isset($___P___['funcs'][$___NSCB___])){$cb=$___NSCB___;}elseif($___NSSP___!==false){$___NSSH___=substr($___NSCB___,$___NSSP___+1);if(isset($___P___['funcs'][$___NSSH___])){$cb=$___NSSH___;}}}if(is_string($cb)&&isset($___P___['funcs'][$cb])){$s=$___P___['funcs'][$cb];$sp=$___P___['funcParams'][$cb]??[];$fet=$___P___['funcET'][$cb]??null;$___CBHR___=false;$___CBHV___=false;foreach($sp as $___CBPP___){$___CBFL___=(int)($___CBPP___[2]??0);if($___CBFL___&1){$___CBHR___=true;}if($___CBFL___&2){$___CBHV___=true;}}if($___CBHR___&&!$___CBHV___){$___CBSIG___='';$___CBARR___=[];$___CBOUT___='';foreach($sp as $___CBI___=>$___CBPP___){$___CBPV___='$___CBA'.$___CBI___;$___CBIR___=((int)($___CBPP___[2]??0)&1)===1;$___CBSIG___.=($___CBIR___?'&':'').$___CBPV___.' = null, ';$___CBARR___[]=$___CBPV___;if($___CBIR___){$___CBOUT___.=$___CBPV___.' = $___EMPTYV___['.var_export((string)$___CBPP___[0],true).'];';}}$___CBSIG___=rtrim($___CBSIG___,', ');$___CBID___=(int)($GLOBALS['__awa_cbseq']=($GLOBALS['__awa_cbseq']??0)+1);$GLOBALS['__awa_cbreg'][$___CBID___]=[$___RUN___,$___PAD___,$s,$sp,$fet];return eval('return function('.$___CBSIG___.') { $___CBRG___=$GLOBALS["__awa_cbreg"]['.$___CBID___.']; $___RUN2___=$___CBRG___[0]; $___PAD2___=$___CBRG___[1]; $___SEG2___=$___CBRG___[2]; $___SP2___=$___CBRG___[3]; $___FET2___=$___CBRG___[4]; $___CBCA___ = array_slice(['.implode(', ',$___CBARR___).'], 0, func_num_args()); if ($___SP2___ !== []) { $___CBCA___ = $___PAD2___($___SP2___, $___CBCA___); } $___EMPTYV___ = []; $___CBR___ = $___RUN2___($___SEG2___, $___EMPTYV___, null, $___CBCA___, false, $___FET2___); '.$___CBOUT___.' return $___CBR___;};');}return function(...$a)use(&$___RUN___,&$___PAD___,$s,$sp,$fet){$___EMPTYV___=[];return $___RUN___($s,$___EMPTYV___,null,$___PAD___($sp,$a),false,$fet);};}if(is_array($cb)&&count($cb)===2){$o=$cb[0];$m=$cb[1];if(is_object($o)&&isset($o->$___META___)&&isset($___P___['classes'][$o->$___META___]['methods'][$m])){return function(...$a)use(&$___CALLMETHOD___,$o,$m){return $___CALLMETHOD___($o,$m,$a);};}if(is_string($o)&&isset($___P___['classes'][$o]['methods'][$m])){$s=$___P___['classes'][$o]['methods'][$m];$sp=$___P___['classParams'][$o][$m]??[];$cet=$___P___['classET'][$o][$m]??null;return function(...$a)use(&$___RUN___,&$___PAD___,$s,$sp,$cet,$o,&$___CALLEDCLS___){$___EMPTYV___=[];$___CALLEDCLS___[]=$o;try{return $___RUN___($s,$___EMPTYV___,null,$___PAD___($sp,$a),false,$cet);}finally{array_pop($___CALLEDCLS___);}};}}if(is_string($cb)&&strpos($cb,'::')!==false){$p=explode('::',$cb,2);if(isset($___P___['classes'][$p[0]]['methods'][$p[1]])){$s=$___P___['classes'][$p[0]]['methods'][$p[1]];$sp=$___P___['classParams'][$p[0]][$p[1]]??[];$cet=$___P___['classET'][$p[0]][$p[1]]??null;return function(...$a)use(&$___RUN___,&$___PAD___,$s,$sp,$cet,$p,&$___CALLEDCLS___){$___EMPTYV___=[];$___CALLEDCLS___[]=$p[0];try{return $___RUN___($s,$___EMPTYV___,null,$___PAD___($sp,$a),false,$cet);}finally{array_pop($___CALLEDCLS___);}};}}return $cb;};
$___NEWOBJ___=function($cls,$args)use(&$___RUN___,$___P___,$___META___,$___MO___,$___RCLS___,$___FIXREF___,&$___CALLMETHOD___,$___BINDARGS___,&$___CALLEDCLS___){if(is_string($cls)&&strncmp($cls,"\x00lsb:",5)===0){$cls=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:substr($cls,5);}if(isset($___P___['classes'][$cls])){$o=new \stdClass();$o->$___META___=$cls;$___PDEFS___=[];$___CC___=$cls;$___G___=0;while(is_string($___CC___)&&$___CC___!==''&&isset($___P___['classes'][$___CC___])&&$___G___++<64){foreach(($___P___['classes'][$___CC___]['props']??[]) as $pn=>$def){if(!array_key_exists($pn,$___PDEFS___)){$___PDEFS___[$pn]=$def;}}$___CC___=$___P___['classParents'][$___CC___]??null;}foreach($___PDEFS___ as $pn=>$def){$___EMPTYV___=[];$o->$pn=($def===null)?null:$___RUN___($def,$___EMPTYV___,null,[]);}if($___MO___($cls,'__construct')!==null){$___CALLMETHOD___($o,'__construct',$args);}return $o;}$___NOCV___=null;[$args,]=$___BINDARGS___($args,null,$___NOCV___);$cls=$___RCLS___($cls);$rc=new \ReflectionClass($cls);return $rc->newInstanceArgs($args);};
// FCC：一等可调用创建（PHP 8.1+ $o->m(...) / C::m(...) 等）——与 runtime.php
// 参考运行期 $__fcc 逐语义同步：创建期校验（方法不存在/非静态类名 FCC/null
// 接收者）与原生一致；实例 FCC 绑定 $this，类名 FCC 桥接类方法段（调用期压
// called class）；原生对象/类走自行校验后交 Closure::fromCallable。
$___FCC___=function($cb)use(&$___RUN___,$___P___,$___META___,&$___CALLMETHOD___,$___MO___,&$___PAD___,&$___CALLEDCLS___){if(is_array($cb)&&count($cb)===2){$__o=$cb[0];$__m=$cb[1];if($__o===null){throw new \Error('Call to a member function '.(is_string($__m)?$__m:'').'() on null');}if(is_object($__o)&&isset($__o->$___META___)&&is_string($__o->$___META___)){$__cls=$__o->$___META___;if($___MO___($__cls,$__m)===null){if(!isset($___P___['classes'][$__cls]['methods']['__call'])){throw new \Error("Call to undefined method {$__cls}::{$__m}()");}}return function(...$a)use(&$___CALLMETHOD___,$__o,$__m){return $___CALLMETHOD___($__o,$__m,$a);};}}if(is_string($cb)&&strpos($cb,'::')!==false){$__p=explode('::',$cb,2);$__cls=$__p[0];$__m=$__p[1];if(isset($___P___['classes'][$__cls])){$__mo=$___MO___($__cls,$__m);if($__mo===null){if(isset($___P___['classes'][$__cls]['methods']['__callStatic'])){$__seg=$___P___['classes'][$__cls]['methods']['__callStatic'];$__sp=$___P___['classParams'][$__cls]['__callStatic']??[];$__cet=$___P___['classET'][$__cls]['__callStatic']??null;return function(...$a)use(&$___RUN___,&$___PAD___,$__seg,$__sp,$__cet,$__cls,$__m,&$___CALLEDCLS___){$___EMPTYV___=[];$___CALLEDCLS___[]=$__cls;try{return $___RUN___($__seg,$___EMPTYV___,null,$___PAD___($__sp,array_merge([$__m],$a)),false,$__cet);}finally{array_pop($___CALLEDCLS___);}};}throw new \Error("Call to undefined method {$__cls}::{$__m}()");}if(empty($___P___['classStatic'][$__mo][$__m])){throw new \Error("Non-static method {$__cls}::{$__m}() cannot be called statically");}$__seg=$___P___['classes'][$__mo]['methods'][$__m];$__sp=$___P___['classParams'][$__mo][$__m]??[];$__cet=$___P___['classET'][$__mo][$__m]??null;return function(...$a)use(&$___RUN___,&$___PAD___,$__seg,$__sp,$__cet,$__cls,&$___CALLEDCLS___){$___EMPTYV___=[];$___CALLEDCLS___[]=$__cls;try{return $___RUN___($__seg,$___EMPTYV___,null,$___PAD___($__sp,$a),false,$__cet);}finally{array_pop($___CALLEDCLS___);}};}}if(is_array($cb)&&count($cb)===2&&is_object($cb[0])){if(!method_exists($cb[0],$cb[1])&&!method_exists($cb[0],'__call')){throw new \Error('Call to undefined method '.get_class($cb[0]).'::'.$cb[1].'()');}return \Closure::fromCallable($cb);}if(is_string($cb)&&strpos($cb,'::')!==false){$__p=explode('::',$cb,2);if((class_exists($__p[0])||interface_exists($__p[0]))&&!isset($___P___['classes'][$__p[0]])){if(!method_exists($__p[0],$__p[1])&&!method_exists($__p[0],'__callStatic')){throw new \Error("Call to undefined method {$__p[0]}::{$__p[1]}()");}if(method_exists($__p[0],$__p[1])&&!(new \ReflectionMethod($__p[0],$__p[1]))->isStatic()){throw new \Error("Non-static method {$__p[0]}::{$__p[1]}() cannot be called statically");}}return \Closure::fromCallable($cb);}return \Closure::fromCallable($cb);};
$___CALLFUNC___=function($name,$args,&$cv=null,$rrDst=null)use(&$___RUN___,$___P___,$___VMCB___,&$___PAD___,$___BINDARGS___){if(is_string($name)&&!isset($___P___['funcs'][$name])){$name=ltrim($name,'\\');}if(isset($___P___['funcs'][$name])){$sp=$___P___['funcParams'][$name]??[];[$args,$refs]=$___BINDARGS___($args,$sp,$cv);$args=$___PAD___($sp,$args);$___EMPTYV___=($rrDst!==null)?["\x01rr"=>null]:[];$r=$___RUN___($___P___['funcs'][$name],$___EMPTYV___,null,$args,false,$___P___['funcET'][$name] ?? null);foreach($refs as $i=>$mm){if($cv!==null&&array_key_exists($mm[1],$___EMPTYV___)){$cv[$mm[0]]=$___EMPTYV___[$mm[1]];}}if($rrDst!==null&&$cv!==null){if(!array_key_exists("\x01rr",$___EMPTYV___)){$___EMPTYV___["\x01rr"]=null;}$cv[$rrDst]=&$___EMPTYV___["\x01rr"];}return $r;}if(($name==='call_user_func'||$name==='call_user_func_array'||$name==='forward_static_call'||$name==='forward_static_call_array'||$name==='array_map')&&isset($args[0])){$args[0]=$___VMCB___($args[0]);return call_user_func_array($name,$args);}if(($name==='array_filter'||$name==='array_reduce'||$name==='array_walk'||$name==='usort'||$name==='uasort'||$name==='uksort'||$name==='preg_replace_callback')&&isset($args[1])){$args[1]=$___VMCB___($args[1]);return call_user_func_array($name,$args);}if($rrDst!==null){foreach($args as $i=>$a){if(is_array($a)&&($a[0]??'')==='__vmref__'){if(!array_key_exists($a[1],$cv)){$cv[$a[1]]=null;}$args[$i]=&$cv[$a[1]];}}$___RVR___=&call_user_func_array($name,$args);if($cv!==null){$cv[$rrDst]=&$___RVR___;}return $___RVR___;}foreach($args as $i=>$a){if(is_array($a)&&($a[0]??'')==='__vmref__'){$args[$i]=$a[2]??null;}}return call_user_func_array($name,$args);};
$___GFRAME___=[];
$___INCTRACK___=[];
// 原生函数间接分发：nativeIdx → 真实函数名（natTbl 与字节码一同打包，可编码/置换），
// 静态分析看不到 strlen/array_map 等调用点。高阶函数（array_map/usort/...）的 VM
// 回调参数在此包装为原生闭包，保留原生语义。
$___CALLFN___=function($idx,$args)use($___P___,$___VMCB___,$___META___,&$___CALLEDCLS___){$___FRM___=func_num_args()>2?func_get_arg(2):null;$nt=$___P___['natTbl']??[];$name=is_int($idx)&&isset($nt[$idx])?(string)$nt[$idx]:(string)$idx;if($name!==''&&$name[0]==='\\'){$name=substr($name,1);}if($name!==''&&strpos($name,'\\')!==false&&strpos($name,'::')===false&&!function_exists($name)&&function_exists(substr($name,strrpos($name,'\\')+1))){$name=substr($name,strrpos($name,'\\')+1);}if($name==='get_class'&&isset($args[0])&&is_object($args[0])&&isset($args[0]->$___META___)&&is_string($args[0]->$___META___)){return $args[0]->$___META___;}if($name==='get_parent_class'&&isset($args[0])&&is_object($args[0])&&isset($args[0]->$___META___)&&is_string($args[0]->$___META___)){return $___P___['classParents'][$args[0]->$___META___]??false;}if($name==='get_called_class'){if($___CALLEDCLS___===[]){throw new \Error('get_called_class(): Called from outside a class');}return $___CALLEDCLS___[count($___CALLEDCLS___)-1];}if(($name==='call_user_func'||$name==='call_user_func_array'||$name==='forward_static_call'||$name==='forward_static_call_array'||$name==='array_map')&&isset($args[0])){$args[0]=$___VMCB___($args[0]);return call_user_func_array($name,$args);}if(($name==='array_filter'||$name==='array_reduce'||$name==='array_walk'||$name==='usort'||$name==='uasort'||$name==='uksort'||$name==='preg_replace_callback')&&isset($args[1])){$args[1]=$___VMCB___($args[1]);return call_user_func_array($name,$args);}if($name==='compact'){$___O___=[];foreach($args as $___IT___){foreach((array)$___IT___ as $___VN___){if(!is_string($___VN___)){continue;}$___K___='$'.$___VN___;if(is_array($___FRM___)&&array_key_exists($___K___,$___FRM___)){$___O___[$___VN___]=$___FRM___[$___K___];}}}return $___O___;}if($name==='get_defined_vars'){$___O___=[];if(is_array($___FRM___)){foreach($___FRM___ as $___K2___=>$___V2___){if($___K2___==='$GLOBALS'||strpos($___K2___,"\x01")===0){continue;}$___O___[ltrim($___K2___,'$')]=$___V2___;}}return $___O___;}return call_user_func_array($name,$args);};
$___INC___=function($v,$d){if(is_int($v)||is_float($v)){return $v+$d;}if(is_null($v)){return $d>0?1:$v;}if(is_bool($v)){return $v;}if(is_array($v)){throw new \TypeError($d>0?'Cannot increment array':'Cannot decrement array');}if(is_string($v)){if(is_numeric($v)){return (strpbrk($v,'.eE')!==false)?(float)$v+$d:(int)$v+$d;}if($v===''){return $d>0?'1':$v;}if($d<0){return $v;}$s=$v;$carry=true;for($i=strlen($s)-1;$i>=0;$i--){$ch=$s[$i];if($ch>='a'&&$ch<'z'){$s[$i]=chr(ord($ch)+1);$carry=false;break;}if($ch==='z'){$s[$i]='a';continue;}if($ch>='A'&&$ch<'Z'){$s[$i]=chr(ord($ch)+1);$carry=false;break;}if($ch==='Z'){$s[$i]='A';continue;}if($ch>='0'&&$ch<'9'){$s[$i]=chr(ord($ch)+1);$carry=false;break;}if($ch==='9'){$s[$i]='0';continue;}$carry=false;break;}if($carry){$f=$v[0];$s=(($f==='Z')?'A':(($f==='z')?'a':'1')).$s;}return $s;}return $v+$d;};
$___DIV___=function($a,$b){if($b===null||is_bool($b)||is_int($b)||is_float($b)||(is_string($b)&&is_numeric($b))){if($b==0){throw new \DivisionByZeroError('Division by zero');}}return $a/$b;};
$___MOD___=function($a,$b){if($b===null||is_bool($b)||is_int($b)||is_float($b)||(is_string($b)&&is_numeric($b))){if((int)$b===0){throw new \DivisionByZeroError('Modulo by zero');}}return $a%$b;};
/*___MORPH___*/
$___CLSPECS___=[];$___RUN___=function($___CODE___,&$___VARS___,$___THIS___,$___INIT___,$___ISG___=false,$___EXTAB___=null,$___NW___=false)use(&$___RUN___,$___P___,$___META___,$___IDXGET___,$___PROPGET___,$___PROPSET___,$___NEWOBJ___,$___CALLFUNC___,$___CALLMETHOD___,$___CALLFN___,$___FCC___,$___PATHGET___,$___INC___,$___DIV___,$___MOD___,$___TOSTR___,$___INSTOF___,$___CCO___,$___MO___,$___RCLS___,$___FIXREF___,$___BINDARGS___,$___BINDNATIVE___,&$___GFRAME___,&$___PAD___,&$___INCTRACK___,&$___CALLEDCLS___,&$___CLSPECS___){
// —— 生成器入口（段首 GEN_HEAD 标记）——
// 该段是"含 yield 的函数/方法/闭包体"。此处【不执行】它，而是返回一个原生 Generator
// 作为桥：调用方第一次取项时才创建 Fiber 并启动解释器，段内 YIELD 通过 Fiber::suspend
// 把 (key,value) 交给桥、桥再 yield 给调用方；调用方 send() 的值经 Fiber::resume 回注，
// 于是惰性求值、双向传值、getReturn()、foreach、iterator_to_array 全部保持 PHP 原生语义。
// 桥内以 NOWRAP=true 重入同一段（GEN_HEAD 执行时是空操作），标记不剥离——剥离会
// 整体前移指令下标，而异常表记录的是绝对 pc，错位会让 try/catch/finally 路由错乱。
if(!$___NW___&&isset($___CODE___[0][0])&&$___CODE___[0][0]===___GENHEADOP___){
return (function($___GR___,$___GC___,&$___GV___,$___GT___,$___GI___,$___GS___,$___GE___){$___FB___=new \Fiber(function()use($___GR___,$___GC___,&$___GV___,$___GT___,$___GI___,$___GS___,$___GE___){return $___GR___($___GC___,$___GV___,$___GT___,$___GI___,$___GS___,$___GE___,true);});$___CV___=$___FB___->start();while(!$___FB___->isTerminated()){$___SV___=yield $___CV___[0]=>$___CV___[1];$___CV___=$___FB___->resume($___SV___);}return $___FB___->getReturn();})($___RUN___,$___CODE___,$___VARS___,$___THIS___,$___INIT___,$___ISG___,$___EXTAB___);}
$___MCPLAIN___=[];$___MCFLAGS___=[];
// —— 操作数栈编码（性能关键路径）——
// 旧实现把**每个**压栈值 serialize() 后用 str_repeat+substr 现算 XOR 掩码，出栈再
// unserialize()：一次 serialize/unserialize 对（含 str_repeat 分配）约 0.3μs，而字节码
// 解释器每执行一条指令至少要 1 压 1 弹 —— 实测该编码占 VM 总耗时的 75%（1160ms 中 881ms），
// 解释执行本身的调度只占零头。现改为**按类型分流**：整型走单次 int XOR、字符串走单次
// 串 XOR（掩码从预生成的 8KB 长掩码 substr，不再每次 str_repeat）、浮点/布尔/null 直存
// （无法 XOR 且本就不泄露结构）、数组仍 serialize+XOR（保留最强保护）、大值与对象走原路径。
// 保护强度不降：栈内仍无明文整型/字符串，只是把「每次重新造掩码 + 序列化」换成一次运算。
$___MCKEY___=substr(hash('sha256',(string)microtime(true).(string)memory_get_usage(),true),0,32);
$___MCPAD___=str_repeat($___MCKEY___,256);
$___MCKI___=unpack('q',substr($___MCKEY___,0,8))[1];
/*___MCBOOT___*/
// 出栈解码内联在闭包里（不再二次调用 $MCDEC）：每多一层闭包调用 ≈ 26ns，而每条字节码
// 指令都要弹栈，解释 260 万条指令时这一层就是上百毫秒级开销。
$___MCPOP___=function()use(&$___STACK___,&$___MCFLAGS___,&$___MCPLAIN___,$___MCPAD___,$___MCKI___){$___F___=array_pop($___MCFLAGS___);$___V___=array_pop($___STACK___);if($___F___===null)return null;if($___F___===3)return $___V___^$___MCKI___;if($___F___===4)return $___V___^substr($___MCPAD___,0,strlen($___V___));if($___F___===1)return $___MCPLAIN___[$___V___];if($___F___===2)return $___V___[1];if($___F___===5)return $___V___;return unserialize($___V___^substr($___MCPAD___,0,strlen($___V___)));};
$___MCPEEK___=function()use(&$___STACK___,&$___MCFLAGS___,&$___MCPLAIN___,$___MCPAD___,$___MCKI___){$___C___=count($___STACK___);if(!$___C___)return null;$___F___=$___MCFLAGS___[$___C___-1];$___V___=$___STACK___[$___C___-1];if($___F___===3)return $___V___^$___MCKI___;if($___F___===4)return $___V___^substr($___MCPAD___,0,strlen($___V___));if($___F___===1)return $___MCPLAIN___[$___V___];if($___F___===2)return $___V___[1];if($___F___===5)return $___V___;return unserialize($___V___^substr($___MCPAD___,0,strlen($___V___)));};$___PC___=0;$___N___=count($___CODE___);$___YAK___=0;$___PRB___=0;$___PZ___=0;$___PZ0___=0;$___RET___=null;$___RETSET___=false;$___PENDING___=null;$___INFINALLY___=false;$___LOOP___=true;/*___SELFCHECK___*/
// —— 异常处理（try/catch/finally 真编译）——
// 外层 try 包装内层取指循环：运行期 opcode 抛出的异常（除法错 / 调用用户码 / THROW）在此
// 捕获，按异常表（exTab，绝对 pc 区间 + 处理器 pc）路由到 catch 或 finally；无处理器则重抛。
// 与静态参考运行时 runtime.php::__exec 的异常分发保持同一套语义。
while($___LOOP___){try{
while($___PC___<$___N___){___INLOOP_PROBE___
$___INS___=$___CODE___[$___PC___++];$___OP___=($___INS___[0]^___SCRAMBLE___)^($___PZ___^$___PZ0___);$___JT___=___JTARR___[$___OP___^___SCRAMBLE2___]??0;switch($___JT___){___SWITCH___
default:break 2;}}
$___LOOP___=false;
}catch(\Throwable $___XERR___){
// 污染态（反调试命中 / 脱壳自检命中）下，指令流已错乱，任何异常都只是错乱的副产物：
// 直接静默收尾（返回栈顶或 null），不再 rethrow —— 避免把 "count(): null given" 这类
// VM 内部致命错误连同文件名行号抛给攻击者，也避免出现可下断点的错误路径。
// 正常运行时 PZ/PZ0 恒为 0，本行等同不存在。
if($___PZ___|$___PZ0___){break;}
if($___INFINALLY___){throw $___XERR___;}
$___XPT___=$___PC___-1;$___XHANDLED___=false;
if($___EXTAB___!==null){
$___XH___=null;$___XHS___=PHP_INT_MAX;
foreach($___EXTAB___ as $___XE___){if($___XE___[0]<=$___XPT___&&$___XPT___<$___XE___[1]){$___XSZ___=$___XE___[1]-$___XE___[0];$___XOK___=($___XE___[3]==='finally')||($___XE___[4]===''||$___XERR___ instanceof $___XE___[4]);if($___XOK___&&$___XSZ___<$___XHS___){$___XHS___=$___XSZ___;$___XH___=$___XE___;}}}
if($___XH___!==null){if($___XH___[3]==='finally'){$___PENDING___=$___XERR___;$___PC___=$___XH___[2];}else{if($___XH___[5]!==''){$___VARS___[$___XH___[5]]=$___XERR___;}$___PC___=$___XH___[2];$___PENDING___=null;}$___XHANDLED___=true;}
}
if($___XHANDLED___){continue;}throw $___XERR___;
}}return $___RETSET___?$___RET___:(is_array($___STACK___)&&count($___STACK___)?$___MCPOP___():null);};
TPL;
    }

    /**
     * VM 内反调试探针：dispatch 循环内每 N 条指令复检一次调试器 / hook 扩展。
     *
     * 设计要点：
     *  - 检查点间隔由盐派生（512~8192 条指令），每个构建不同，无法按固定周期下断点；
     *  - 只认强信号（phpdbg SAPI / uopz / runkit7 / xdebug 实际挂载调试器），
     *    不因「装了 xdebug 但没在调试」误杀正常环境；
     *  - 命中不 exit：把盐派生的污染值写进 $___PZ___，后者在每轮取指时异或进 opcode，
     *    指令流静默错乱并提前结束——没有可下断点的 exit，也没有固定 if 特征；
     *  - 正常运行时 $___PZ___ 恒 0，opcode 解码结果不变（零语义影响、开销约 2~3 ns/指令）。
     */
    private function inLoopProbe(): string
    {
        $shift = $this->salt->deriveInt('vm-inloop-shift', 9, 13);      // 512 ~ 8192
        $mask  = (1 << $shift) - 1;
        $xor   = $this->salt->deriveInt('vm-inloop-xor', 0x10000, 0x7FFFFF);

        $body = '$___PZ___=((int)(PHP_SAPI===\'phpdbg\')'
            . '|(int)extension_loaded(\'uopz\')'
            . '|(int)extension_loaded(\'runkit7\')'
            . '|(int)(function_exists(\'xdebug_is_debugger_active\')&&xdebug_is_debugger_active()))'
            . '?' . $xor . ':0;';
        // 脱壳自检的周期复检：即便初始化的自检行被静态 patch 掉，dispatch 循环内也会每 N 条
        // 指令重新判定一次并重新种下污染因子 —— 单点 patch 不足以恢复执行。
        // 开销：每 512~8192 条指令一次 defined+constant+sha256（约 0.3µs），可忽略。
        if ($this->vmSelfCheck) {
            $body .= 'if(' . ShellBinding::isUnboundExpr($this->salt) . '){$___PZ0___=' . $this->selfCheckXor() . ';}';
        }
        return 'if(!(++$___PRB___&' . $mask . ')){' . $body . '}';
    }

    /** 自检污染因子（盐派生：每个构建不同，无固定特征值可 patch）。 */
    private function selfCheckXor(): int
    {
        return $this->salt->deriveInt('vm-selfcheck-xor', 0x10000, 0x7FFFFF);
    }

    /**
     * VM 高级环境自检（脱壳独立执行检测）初始化块。
     *
     * 解释器启动前校验「外壳绑定标记」：该常量由混淆器在最外层（编码壳之外）定义，仅完整混淆
     * 文件携带。一旦把 VM 内层（runtime 闭包 + 字节码）单独抠出独立运行、或把外层标记 define
     * 整行删掉，常量即消失 → 把盐派生的非零污染因子写进 $___PZ0___，后者在每轮取指时与
     * 循环期 $___PZ___ 一并异或进 opcode 解码 → 指令流静默错乱、提前结束，无可下断点的 exit。
     *
     * 仅在 $this->vmSelfCheck 为真时注入（由 Obfuscator 在 vm+vm_selfcheck 开启时显式传入，
     * 裸产物构建默认关，避免 vm_inloop_probe 等直接 buildArtifact 的测试误伤）。
     * 正常（完整文件）运行：常量存在且值匹配 → $___PZ0___ 恒 0，opcode 解码结果不变（零语义影响）。
     */
    private function selfCheckInit(): string
    {
        if (!$this->vmSelfCheck) {
            return '';
        }
        $xor = $this->selfCheckXor();
        $expr = ShellBinding::isUnboundExpr($this->salt);
        return 'if(' . $expr . '){$___PZ0___=' . $xor . ';}';
    }

    /**
     * 操作数栈引导块：依据 JIT 模式生成「压栈/出栈/窥视」闭包与初始栈。
     *
     * @param bool $jit true=内联编码栈（MCENC 编码逻辑直接内联进 MCPUSH，去掉嵌套闭包调用，
     *                  每次压栈省一层调用开销 ≈ 26ns；整段解释器保持平坦大函数，利于 OPcache JIT 追踪）；
     *                 false=旧闭包栈（MCENC 闭包 + MCPUSH 调用它），最大兼容。
     * 编码策略（与 1.1.2 一致，保护强度不降）：整型单次 int XOR、字符串单次串 XOR
     * （掩码从预生成 8KB 长掩码 substr）、浮点/布尔/null 直存、数组 serialize+XOR、
     * 大值/对象落明文槽 $___MCPLAIN___；栈内仍无明文整型/字符串。
     */
    private function stackBootstrap(bool $jit): string
    {
        $pop = '$___F___=array_pop($___MCFLAGS___);$___V___=array_pop($___STACK___);'
            . 'if($___F___===null)return null;'
            . 'if($___F___===3)return $___V___^$___MCKI___;'
            . 'if($___F___===4)return $___V___^substr($___MCPAD___,0,strlen($___V___));'
            . 'if($___F___===1)return $___MCPLAIN___[$___V___];'
            . 'if($___F___===2)return $___V___[1];'
            . 'if($___F___===5)return $___V___;'
            . 'return unserialize($___V___^substr($___MCPAD___,0,strlen($___V___)));';
        $peek = '$___C___=count($___STACK___);if(!$___C___)return null;'
            . '$___F___=$___MCFLAGS___[$___C___-1];$___V___=$___STACK___[$___C___-1];'
            . 'if($___F___===3)return $___V___^$___MCKI___;'
            . 'if($___F___===4)return $___V___^substr($___MCPAD___,0,strlen($___V___));'
            . 'if($___F___===1)return $___MCPLAIN___[$___V___];'
            . 'if($___F___===2)return $___V___[1];'
            . 'if($___F___===5)return $___V___;'
            . 'return unserialize($___V___^substr($___MCPAD___,0,strlen($___V___)));';

        $head = "\$___MCPLAIN___=[];\$___MCFLAGS___=[];\n\$___MCFLAG___=0;\n";
        $foot = "\$___MCPOP___=function()use(&\$___STACK___,&\$___MCFLAGS___,&\$___MCPLAIN___,\$___MCPAD___,\$___MCKI___){" . $pop . "};\n"
            . "\$___MCPEEK___=function()use(&\$___STACK___,&\$___MCFLAGS___,&\$___MCPLAIN___,\$___MCPAD___,\$___MCKI___){" . $peek . "};\n";

        if ($jit) {
            // 内联编码栈：INIT 循环与 MCPUSH 直接内联编码，不调用 MCENC 闭包。
            $init = "foreach(\$___INIT___ as \$___IV___){" . $this->inlineEncodeBlock('$___IV___') . "}\n";
            $push = "\$___MCPUSH___=function(\$v)use(&\$___STACK___,&\$___MCFLAGS___,&\$___MCPLAIN___,\$___MCPAD___,\$___MCKI___,&\$___MCFLAG___){"
                . $this->inlineEncodeBlock('$v') . "};\n";
            return $head . $init . $push . $foot;
        }
        // 旧闭包栈：MCENC 闭包（设置 $___MCFLAG___）+ MCPUSH 调用它，最大兼容。
        $mcenc = '$___MCENC___=function($v)use(&$___MCPLAIN___,&$___MCFLAG___,$___MCPAD___,$___MCKI___){'
            . 'if(is_int($v)){$___MCFLAG___=3;return $v^$___MCKI___;}'
            . 'if(is_string($v)){$___MCL___=strlen($v);if($___MCL___===0){$___MCFLAG___=4;return \'\';}if($___MCL___>8192){$___MCFLAG___=2;return [\'#\',$v];}$___MCFLAG___=4;return $v^substr($___MCPAD___,0,$___MCL___);}'
            . 'if(is_float($v)||is_bool($v)||$v===null){$___MCFLAG___=5;return $v;}'
            . 'if(is_array($v)){if(count($v)>128){$___MCFLAG___=2;return [\'#\',$v];}$___MCHR___=false;foreach(array_keys($v) as $___MRK___){if(ReflectionReference::fromArrayElement($v,$___MRK___)!==null){$___MCHR___=true;break;}}if($___MCHR___){$___MCPLAIN___[]=$v;$___MCFLAG___=1;return count($___MCPLAIN___)-1;}try{$___MCS___=serialize($v);}catch(\Throwable $___MCE___){$___MCPLAIN___[]=$v;$___MCFLAG___=1;return count($___MCPLAIN___)-1;}$___MCL___=strlen($___MCS___);if($___MCL___>8192){$___MCFLAG___=2;return [\'#\',$v];}$___MCFLAG___=0;return $___MCS___^substr($___MCPAD___,0,$___MCL___);}'
            . '$___MCPLAIN___[]=$v;$___MCFLAG___=1;return count($___MCPLAIN___)-1;};' . "\n";
        $init = "foreach(\$___INIT___ as \$___IV___){\$___STACK___[]=\$___MCENC___(\$___IV___);\$___MCFLAGS___[]=\$___MCFLAG___;}\n";
        $push = "\$___MCPUSH___=function(\$v)use(&\$___STACK___,&\$___MCFLAGS___,&\$___MCENC___,&\$___MCFLAG___){\$___STACK___[]=\$___MCENC___(\$v);\$___MCFLAGS___[]=\$___MCFLAG___;};\n";
        return $head . $mcenc . $init . $push . $foot;
    }

    /**
     * 内联编码块：把 $v（待编码表达式，如 '$v' / '$___IV___'）编码后压栈并设置 $___MCFLAG___。
     * 全程无 continue/break，可同时用于 INIT 循环与 MCPUSH 闭包（闭包内 continue/break 非法）。
     * 注意：本块使用 $___MCE_L___/$___MCE_S___/$___MCE_P___/$___MCE_E___ 作局部临时名，
     * 与 handler 模板的 $___T*___ 不冲突。
     */
    private function inlineEncodeBlock(string $v): string
    {
        return
            "if(is_int({$v})){\$___MCFLAG___=3;\$___STACK___[]={$v}^\$___MCKI___;}"
            . "elseif(is_string({$v})){\$___MCE_L___=strlen({$v});"
            .   "if(\$___MCE_L___===0){\$___MCFLAG___=4;\$___STACK___[]='';}"
            .   "elseif(\$___MCE_L___>8192){\$___MCFLAG___=2;\$___STACK___[]=['#',{$v}];}"
            .   "else{\$___MCFLAG___=4;\$___STACK___[]={$v}^substr(\$___MCPAD___,0,\$___MCE_L___);}"
            . "}"
            . "elseif(is_float({$v})||is_bool({$v})||{$v}===null){\$___MCFLAG___=5;\$___STACK___[]={$v};}"
            . "elseif(is_array({$v})){"
            // 大数组（token 流 / 程序表等，count>128）直接 O(1) 原值入栈，绝不 serialize：
            // 否则循环里每次读大数组变量压栈都会全量序列化数 MB，形成 O(N²) 灾难（自举卡死根因）。
            .   "if(count({$v})>128){\$___MCFLAG___=2;\$___STACK___[]=['#',{$v}];}else{"
            .   "\$___MCE_HR___=false;"
            .   "\$___MCE_K___=array_keys({$v});\$___MCE_I___=0;"
            .     "while(!\$___MCE_HR___&&\$___MCE_I___<count(\$___MCE_K___)){"
            .       "if(ReflectionReference::fromArrayElement({$v},\$___MCE_K___[\$___MCE_I___])!==null){\$___MCE_HR___=true;}"
            .       "\$___MCE_I___++;}"
            .   "if(\$___MCE_HR___){\$___MCPLAIN___[]={$v};\$___MCFLAG___=1;\$___STACK___[]=count(\$___MCPLAIN___)-1;}"
            .   "else{\$___MCE_P___=false;try{\$___MCE_S___=serialize({$v});}catch(\Throwable \$___MCE_E___){\$___MCE_P___=true;}"
            .   "if(\$___MCE_P___){\$___MCPLAIN___[]={$v};\$___MCFLAG___=1;\$___STACK___[]=count(\$___MCPLAIN___)-1;}"
            .   "else{\$___MCE_L___=strlen(\$___MCE_S___);"
            .     "if(\$___MCE_L___>8192){\$___MCFLAG___=2;\$___STACK___[]=['#',{$v}];}"
            .     "else{\$___MCFLAG___=0;\$___STACK___[]=\$___MCE_S___^substr(\$___MCPAD___,0,\$___MCE_L___);}"
            .   "}"
            . "}"
            . "}"
            . "}"
. "else{\$___MCPLAIN___[]={$v};\$___MCFLAG___=1;\$___STACK___[]=count(\$___MCPLAIN___)-1;}"
            . "\$___MCFLAGS___[]=\$___MCFLAG___;";
    }

    /**
     * 超级指令的 case 体：把各子指令的 handler 依次内联拼接。
     *
     * 子 handler 里的 `$___INS___[k]` 要整体右移到本超级指令的操作数区
     *（操作数是"子指令操作数平铺"）。
     *
     * v1.2.11：被吸收的子指令已从段里**真删除**（不再用 NOP 占位），段随之变短、
     * 跳转与异常表由 VmSuperIsa 同步重算。因此这里不再需要 `$___PC___ += n-1`
     * 跳过占位——下一条要执行的指令就在本超级指令的紧邻位置，pc 自然 +1 即可。
     */
    private function superBody(int $logical): string
    {
        $meta = $this->supers[$logical] ?? null;
        if ($meta === null) {
            return '';
        }
        $code = '';
        $base = 1;
        foreach ($meta as $sub) {
            $subOp = (int) $sub[0];
            $argc = (int) $sub[1];
            $body = $this->caseBody($subOp);
            if ($body !== '') {
                $b = $base;
                $body = preg_replace_callback(
                    '/\$___INS___\[(\d+)\]/',
                    static function (array $m) use ($b): string {
                        return '$___INS___[' . ($b + (int) $m[1] - 1) . ']';
                    },
                    $body
                );
                $code .= $body;
            }
            $base += $argc;
        }
        return $code;
    }

    /**
     * PHPRUN 的 global 语义桥：把不透明载荷里的顶层变量预先绑成 $GLOBALS 的引用。
     *
     * 为什么必须有这段：PHPRUN 的 eval() 跑在解释器闭包内，载荷里的顶层赋值落在
     * 「闭包局部变量」上，而不是真实全局符号表。载荷里的函数如果用 `global $x`
     * 或 `$GLOBALS['x']` 访问同一个变量，就只能读到未定义的 null —— 表现为
     * 「函数里的全局变量全是空值」，且没有任何报错（v1.2.10 及以前一直存在）。
     *
     * 触发场景：shell:vm 遇到无法直接编译的源码（如 statemachine 层产出的
     * `case(表达式)` 标签、命名空间块、真实类声明）时整体改走不透明载荷执行 ——
     * high/max/ultra 档因此会踩到。直接编译路径不经过 PHPRUN，GLOBAL_REF 正常。
     *
     * 修法：只针对载荷里【真正声明为全局】的名字建引用 ——
     *   - `global $a, $b;` 里的名字；
     *   - `$GLOBALS['k']` 里的字面量键名。
     * 只绑这些名字，既修好语义，又不会把载荷里成千上万个局部变量灌进 $GLOBALS。
     */
    private function phprunGlobalBind(): string
    {
        return <<<'PHP'
$___GNAMES___=[];$___GFLAG___=0;foreach(['argv','argc','http_response_header'] as $___GA___){if(array_key_exists($___GA___,$GLOBALS)){$___GNAMES___[$___GA___]=1;}}foreach(token_get_all("<?php ".$___TCODE2___) as $___GTK___){if(is_array($___GTK___)){if($___GTK___[0]===T_GLOBAL){$___GFLAG___=1;continue;}if($___GFLAG___===1){if($___GTK___[0]===T_VARIABLE){$___GNAMES___[substr($___GTK___[1],1)]=1;}continue;}if($___GTK___[0]===T_VARIABLE&&$___GTK___[1]==='$GLOBALS'){$___GFLAG___=2;continue;}if($___GFLAG___===2&&$___GTK___[0]===T_CONSTANT_ENCAPSED_STRING){$___GNAMES___[trim($___GTK___[1],'\'"')]=1;$___GFLAG___=0;}}else{if($___GTK___===';'||$___GTK___===']'){$___GFLAG___=0;}}}foreach($___GNAMES___ as $___GN___=>$___GD___){if($___GN___===''||$___GN___==='this'||$___GN___==='GLOBALS'){continue;}if(!array_key_exists($___GN___,$GLOBALS)){$GLOBALS[$___GN___]=null;}${$___GN___}=&$GLOBALS[$___GN___];}
PHP;
    }

    /** 各逻辑操作码对应的 case 体（占位符需带 $ 前缀，最终被替换为随机名） */
    private function caseBody(int $logical): string
    {
        // v1.2.5 指令集加速：超级指令 → 内联展开各子指令 handler。
        // v1.2.11：NOP 占位已取消（合并后直接删除被吸收的指令），此分支仅作历史兼容。
        if ($logical === VmOp::NOP) {
            return ''; // 占位空操作（不改变任何状态）
        }
        if (isset($this->supers[$logical])) {
            return $this->superBody($logical);
        }
        // v1.2.0：参数化 opcode 的逻辑编号按 salt 动态生成，无法用固定 case 常量匹配，
        // 故先查本次构建的 ISA 计划；命中则按计划里的 sub-id 生成族内 switch。
        $fam = $this->isa->familyOf($logical);
        if ($fam !== null) {
            return $this->paramFamilyBody($fam);
        }
        $bin = [
            VmOp::ADD => '($___TA___+$___TB___)', VmOp::SUB => '($___TA___-$___TB___)', VmOp::MUL => '($___TA___*$___TB___)',
            VmOp::DIV => '($___DIV___($___TA___,$___TB___))', VmOp::MOD => '($___MOD___($___TA___,$___TB___))', VmOp::POW => '($___TA___**$___TB___)',
            VmOp::CONCAT => '($___TOSTR___($___TA___).$___TOSTR___($___TB___))', VmOp::BW_AND => '($___TA___&$___TB___)', VmOp::BW_OR => '($___TA___|$___TB___)', VmOp::BW_XOR => '($___TA___^$___TB___)',
            VmOp::BW_SHL => '($___TA___<<$___TB___)', VmOp::BW_SHR => '($___TA___>>$___TB___)', VmOp::EQ => '($___TA___==$___TB___)', VmOp::NE => '($___TA___!=$___TB___)',
            VmOp::LT => '($___TA___<$___TB___)', VmOp::GT => '($___TA___>$___TB___)', VmOp::LE => '($___TA___<=$___TB___)', VmOp::GE => '($___TA___>=$___TB___)',
            VmOp::IDENT => '($___TA___===$___TB___)', VmOp::NIDENT => '($___TA___!==$___TB___)', VmOp::SPACESHIP => '($___TA___<=>$___TB___)', VmOp::BOOL_AND => '($___TA___&&$___TB___)', VmOp::BOOL_OR => '($___TA___||$___TB___)', VmOp::BOOL_XOR => '(((bool)$___TA___)!==((bool)$___TB___))',
        ];
        switch ($logical) {
            case VmOp::PUSH_C:   return $this->cpool ? '$___MCPUSH___($___CPOOL___[$___INS___[1]]);' : '$___MCPUSH___($___INS___[1]);';
            case VmOp::PUSH_V:   return '$___MCPUSH___($___VARS___[$___INS___[1]]??null);';
            case VmOp::PUSH_REF: return '$___MCPUSH___([\'__vmref__\',$___INS___[1],$___VARS___[$___INS___[1]]??null]);';
            case VmOp::PUSH_REF_EL: return '$___MCPUSH___([\'__vmrefel__\',$___INS___[1]]);';
            case VmOp::POP_V:    return '$___VARS___[$___INS___[1]]=$___MCPOP___();';
            case VmOp::DUP:      return '$___MCPUSH___($___MCPEEK___());';
            // DROP：丢弃栈顶。空栈时为空操作——`for` 的 init/step 段是"求值即丢弃"，
            // 但其中有的写法本就不留值（如 `$i = $i + 1` 走 POP_V），有的留值（`$i++`、
            // 函数调用）。编译器无法逐形态判定，统一补一条 DROP，由运行期按栈深度兜底。
            case VmOp::DROP:     return 'if($___STACK___){array_pop($___STACK___);array_pop($___MCFLAGS___);}';
            case VmOp::LOAD_THIS:return '$___MCPUSH___($___THIS___);';
            case VmOp::PUSH_NULL:return '$___MCPUSH___(null);';
            case VmOp::NEG:      return '$___MCPUSH___(-$___MCPOP___());';
            case VmOp::CLONE:    return '$___MCPUSH___(clone $___MCPOP___());';
            // MAKE_CLOSURE：把一段所属 Program 内的字节码包装成【真实 PHP Closure】。
            // 捕获：'*' = 当前帧整表按值捕获（箭头函数）；否则按 CSV 名单逐项捕获，
            // 引用位为 '1' 的变量直接绑定为创建者帧槽位的引用（写完穿透回外层）。
            // 段（funcs/funcParams/funcET）与普通函数同构，故调用期也能走 CALL/CALL_VAR。
            case VmOp::MAKE_CLOSURE: return '$___TCN___=$___INS___[2];$___TCF___=$___INS___[3];$___TCAP___=[];'
                . 'if($___TCN___===\'*\'){foreach($___VARS___ as $___TCK___=>$___TCV___){if($___TCK___===\'$this\'||strpos($___TCK___,"\x01")===0){continue;}$___TCAP___[$___TCK___]=$___TCV___;}}'
                . 'elseif($___TCN___!==\'\'){foreach(explode(\',\',$___TCN___) as $___TCI___=>$___TCK___){'
                . 'if($___TCF___!==\'\'&&($___TCF___[$___TCI___]??\'0\')===\'1\'){$___TCAP___[$___TCK___]=&$___VARS___[$___TCK___];}'
                . 'else{$___TCAP___[$___TCK___]=$___VARS___[$___TCK___]??null;}}}'
                . '$___TSG___=$___P___[\'funcs\'][$___INS___[1]]??null;'
                . '$___TSP2___=$___P___[\'funcParams\'][$___INS___[1]]??[];'
                . '$___TET2___=$___P___[\'funcET\'][$___INS___[1]]??null;'
                . '$___TSELF___=$___INS___[4]?null:$___THIS___;'
                . '$___THR___=false;$___THV___=false;'
                . 'foreach($___TSP2___ as $___TCP___){$___TFL___=(int)($___TCP___[2]??0);if($___TFL___&1){$___THR___=true;}if($___TFL___&2){$___THV___=true;}}'
                . <<<'PHP'
if($___THR___&&!$___THV___){
$___TSIG___='';$___TARR___=[];$___TOUT___='';
foreach($___TSP2___ as $___TCI2___=>$___TCP___){$___TPV___='$___CA'.$___TCI2___;$___TIR___=((int)($___TCP___[2]??0)&1)===1;$___TSIG___.=($___TIR___?'&':'').$___TPV___.' = null, ';$___TARR___[]=$___TPV___;if($___TIR___){$___TOUT___.=$___TPV___.' = $___TV2___['.var_export((string)$___TCP___[0],true).'];';}}
$___TSIG___=rtrim($___TSIG___,', ');
// 经 $GLOBALS 注册表向 eval 闭包传上下文：外层 VM 产物的局部变量会被后续
// VariableObfuscator 改名，而字符串里的变量名不会跟着改；不可在 eval 字符串里 use 外层局部变量。
$___TRID___=(int)($GLOBALS['__awa_clseq']=($GLOBALS['__awa_clseq']??0)+1);
$GLOBALS['__awa_clreg'][$___TRID___]=[$___RUN___,$___PAD___,$___TSG___,$___TCAP___,$___TSP2___,$___TET2___,$___TSELF___];
$___TSRC___='$___TRG___ = $GLOBALS["__awa_clreg"]['.$___TRID___.']; return function('.$___TSIG___.') use ($___TRG___) {'
    .'$___RUNX___=$___TRG___[0];$___PADX___=$___TRG___[1];$___SGX___=$___TRG___[2];$___CAPX___=$___TRG___[3];$___SPX___=$___TRG___[4];$___ETX___=$___TRG___[5];$___SEX___=$___TRG___[6];'
    .'$___TCA___ = array_slice(['.implode(', ',$___TARR___).'], 0, func_num_args());'
    .'if ($___SPX___ !== []) { $___TCA___ = $___PADX___($___SPX___, $___TCA___); }'
    .'$___TV2___ = $___CAPX___;'
    .'$___TR2___ = $___RUNX___($___SGX___, $___TV2___, $___SEX___, $___TCA___, false, $___ETX___);'
    .$___TOUT___.'return $___TR2___;};';
$___TCL___=eval($___TSRC___);unset($GLOBALS['__awa_clreg'][$___TRID___]);$___CLSPECS___[spl_object_id($___TCL___)]=$___TSP2___;$___MCPUSH___($___TCL___);
}else{$___MCPUSH___(function(...$___TAA___)use(&$___RUN___,&$___PAD___,$___TSG___,$___TCAP___,$___TSP2___,$___TET2___,$___TSELF___){$___TV2___=$___TCAP___;if($___TSP2___!==[]){$___TAA___=$___PAD___($___TSP2___,$___TAA___);}return $___RUN___($___TSG___,$___TV2___,$___TSELF___,$___TAA___,false,$___TET2___);});}
PHP;
            case VmOp::BW_NOT:   return '$___MCPUSH___(~$___MCPOP___());';
            // —— 生成器 ——
            // YIELD：栈 [key?, value]（value 在顶）。\Fiber::suspend 把 (key,value) 交给
            // 桥接原生 Generator；恢复时返回调用方 send() 的值，压栈作为 yield 表达式结果。
            // 自动键（`yield $v`）由帧内计数器 $___YAK___ 递增——与 PHP 自增键语义一致。
            case VmOp::YIELD:
                return 'if($___INS___[1]===1){$___YV___=$___MCPOP___();$___YK___=$___MCPOP___();}'
                    . 'else{$___YV___=$___MCPOP___();$___YK___=$___YAK___++;}'
                    . '$___MCPUSH___(\Fiber::suspend([$___YK___,$___YV___]));';
            // YIELD_FROM：Generator 走 rewind/valid/send 显式迭代（保留 send 语义与 return 值），
            // 数组与其它可迭代对象按 foreach 转发（send 值被丢弃，与 PHP 行为一致）。
            case VmOp::YIELD_FROM:
                return '$___YG___=$___MCPOP___();$___YRET___=null;'
                    . 'if($___YG___ instanceof \Generator){$___YG___->rewind();'
                    . 'while($___YG___->valid()){$___YS___=\Fiber::suspend([$___YG___->key(),$___YG___->current()]);'
                    . 'if($___YS___===null){$___YG___->next();}else{$___YG___->send($___YS___);}}'
                    . '$___YRET___=$___YG___->getReturn();}'
                    . 'elseif(is_array($___YG___)||$___YG___ instanceof \Traversable){'
                    . 'foreach($___YG___ as $___YK2___=>$___YV2___){\Fiber::suspend([$___YK2___,$___YV2___]);}}'
                    . '$___MCPUSH___($___YRET___);';
            // GEN_HEAD：段首标记，解释器执行时为空调试指令（真执行路径上会被 RUN 入口剥离）。
            case VmOp::GEN_HEAD: return '';
            case VmOp::BOOL_NOT: return '$___MCPUSH___(!$___MCPOP___());';
            case VmOp::JMP:      return '$___PC___+=$___INS___[1];';
            // —— 状态机专用指令（控制流平坦化的派发快路径）——
            // 历史实现把派发写成「PUSH_V st; PUSH_C s; EQ; JZ 1; JMP」五条指令：每次状态转移
            // 都要走 5 条指令、含 2 次压栈 1 次弹栈（各带一次栈编解码），而分支密集的代码
            // 每轮循环有 2~3 次转移。实测这条链路把 high 档跑成 4546ms（关掉状态机仅 475ms），
            // 近 10 倍开销全在派发上。现用两条专用指令压掉：
            //   SET_ST   var, state        —— 一条指令写状态（省掉 PUSH_C+POP_V 的压/弹）
            //   DISPATCH rel, var, state   —— 一条指令「比对+跳转」（省掉 PUSH_V/PUSH_C/EQ/JZ）
            // 偏移沿用 [1] 位（与 JMP/JZ 一致），使既有的相对跳转重定位逻辑无需改动。
            case VmOp::SET_ST:   return '$___VARS___[$___INS___[1]]=$___INS___[2];';
            case VmOp::DISPATCH: return 'if(($___VARS___[$___INS___[2]]??null)===$___INS___[3]){$___PC___+=$___INS___[1];}';
            case VmOp::JZ:       return '$___TV___=$___MCPOP___();if(!$___TV___){$___PC___+=$___INS___[1];}';
            case VmOp::JNZ:      return '$___TV___=$___MCPOP___();if($___TV___){$___PC___+=$___INS___[1];}';
            case VmOp::CALL:     return '$___TARGC___=$___INS___[2];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___MCPUSH___($___CALLFUNC___($___INS___[1],$___TARGS___,$___VARS___));if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            // CALL_RR：引用返回函数调用 $dst = &g(args)。与 CALL 同构，差异仅：
            // ① argc 在 ins[3]（dst 占 ins[2]）；② 第 4 参传【目标帧槽名】，
            //    callFunc 内按容器元素级把桥接槽 "\x01rr" 的引用写回调用方帧表
            //    （变量级重绑不传播，元素级才沿帧表穿透——与 runtime.php 同步）。
            case VmOp::CALL_RR:  return '$___TARGC___=$___INS___[3];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___CALLFUNC___($___INS___[1],$___TARGS___,$___VARS___,$___INS___[2]);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            case VmOp::CALL_VAR: return '$___TARGC___=$___INS___[1];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TFN___=$___MCPOP___();if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}if(!is_string($___TFN___)&&is_callable($___TFN___)){$___TCID___=is_object($___TFN___)?spl_object_id($___TFN___):-1;if(isset($___CLSPECS___[$___TCID___])){[$___TARGS___,$___TREFS2___]=$___BINDARGS___($___TARGS___,$___CLSPECS___[$___TCID___],$___VARS___);foreach($___TREFS2___ as $___TRI___=>$___TRM___){$___TRN___=$___TRM___[0];if(!array_key_exists($___TRN___,$___VARS___)){$___VARS___[$___TRN___]=null;}$___TARGS___[$___TRI___]=&$___VARS___[$___TRN___];}$___MCPUSH___(call_user_func_array($___TFN___,$___TARGS___));}else{[$___TARGS___,]=$___BINDARGS___($___TARGS___,null,$___VARS___);$___MCPUSH___(call_user_func_array($___TFN___,$___TARGS___));}}else{$___MCPUSH___($___CALLFUNC___((string)$___TFN___,$___TARGS___,$___VARS___));}if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            case VmOp::MECALL:   return '$___TARGC___=$___INS___[1];$___TARGS___=[];$___TM___=$___MCPOP___();for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TOBJ___=$___MCPOP___();if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___MCPUSH___($___CALLMETHOD___($___TOBJ___,(string)$___TM___,$___TARGS___,$___VARS___));if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            case VmOp::NULLSAFE_MECALL: return '$___TARGC___=$___INS___[1];$___TARGS___=[];$___TM___=$___MCPOP___();for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TOBJ___=$___MCPOP___();if($___TOBJ___===null){$___MCPUSH___(null);break;}if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___MCPUSH___($___CALLMETHOD___($___TOBJ___,(string)$___TM___,$___TARGS___,$___VARS___));if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            // FCC（PHP 8.1+ 一等可调用方法语法）——与 runtime.php 参考运行期同语义：
            // 创建期校验（方法不存在 / 非静态类名 FCC / null 接收者）经 $___FCC___。
            // MECALL_FCC：$o->m(...)——栈[对象] → 弹对象压闭包。
            case VmOp::MECALL_FCC: return '$___TOBJ___=$___MCPOP___();$___MCPUSH___($___FCC___([$___TOBJ___,$___INS___[1]]));';
            // MECALL_FCC_VAR：$o->$m(...)——栈[对象, 方法名]
            case VmOp::MECALL_FCC_VAR: return '$___TM___=$___MCPOP___();$___TOBJ___=$___MCPOP___();$___MCPUSH___($___FCC___([$___TOBJ___,(string)$___TM___]));';
            // SCALL_FCC：C::m(...) / self::m(...) / parent::m(...) / static::m(...)——
            // 类操作数标记创建期解析（static:: → called 栈顶；fwd → 标记内原始类名）。
            case VmOp::SCALL_FCC: return '$___TCLS___=$___INS___[1];if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tself:",7)===0){$___TCLS___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,7)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tpar:",6)===0){$___TBSC___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,6)));$___TPCLS___=(class_exists($___TBSC___)||interface_exists($___TBSC___))?get_parent_class($___TBSC___):false;$___TCLS___=$___TPCLS___?:substr($___TCLS___,6);}if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00lsb:",5)===0){$___TCLS___=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,5)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00fwd:",5)===0){$___TCLS___=substr($___TCLS___,5);}$___MCPUSH___($___FCC___($___TCLS___.\'::\'.$___INS___[2]));';
            // SCALL_FCC_VAR：C::$m(...)（动态方法名）——栈[方法名]，类名为操作数
            case VmOp::SCALL_FCC_VAR: return '$___TM___=$___MCPOP___();$___TCLS___=$___INS___[1];if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tself:",7)===0){$___TCLS___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,7)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tpar:",6)===0){$___TBSC___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,6)));$___TPCLS___=(class_exists($___TBSC___)||interface_exists($___TBSC___))?get_parent_class($___TBSC___):false;$___TCLS___=$___TPCLS___?:substr($___TCLS___,6);}if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00lsb:",5)===0){$___TCLS___=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,5)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00fwd:",5)===0){$___TCLS___=substr($___TCLS___,5);}$___MCPUSH___($___FCC___($___TCLS___.\'::\'.(string)$___TM___));';
            // SCALL_FCC_DYN：$cls::m(...) / $cls::$m(...)——栈[类名, 方法名]（类名在下）
            case VmOp::SCALL_FCC_DYN: return '$___TM___=$___MCPOP___();$___TCLS___=$___MCPOP___();$___MCPUSH___($___FCC___((is_string($___TCLS___)?$___TCLS___:\'\').\'::\'.(string)$___TM___));';
            case VmOp::NEW:      return '$___TARGC___=$___INS___[2];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TCLS___=$___INS___[1];if($___TCLS___===\'__VAR__\'){$___TCLS___=$___MCPOP___();}$___MCPUSH___($___NEWOBJ___((string)$___TCLS___,$___TARGS___));';
            case VmOp::PROPGET:  return '$___TO___=$___MCPOP___();$___MCPUSH___($___PROPGET___($___TO___,$___INS___[1]));';
            case VmOp::NULLSAFE_PROPGET: return '$___TO___=$___MCPOP___();$___MCPUSH___($___TO___===null?null:$___PROPGET___($___TO___,$___INS___[1]));';
            case VmOp::PROPSET:  return '$___TV___=$___MCPOP___();$___TO___=$___MCPOP___();$___PROPSET___($___TO___,$___INS___[1],$___TV___);';
            case VmOp::PROPGET_DYN: return '$___TN___=$___MCPOP___();$___TO___=$___MCPOP___();$___MCPUSH___($___PROPGET___($___TO___,$___TN___));';
            case VmOp::PROPSET_DYN: return '$___TV___=$___MCPOP___();$___TN___=$___MCPOP___();$___TO___=$___MCPOP___();$___PROPSET___($___TO___,$___TN___,$___TV___);';
            case VmOp::RET:      return '$___RET___=$___MCPOP___();$___RETSET___=true;break 2;';
            case VmOp::RET_VOID: return '$___RET___=null;$___RETSET___=true;break 2;';
            case VmOp::ECHO:     return '$___TV___=$___MCPOP___();echo $___TOSTR___($___TV___);';
            case VmOp::PRINT_:   return '$___TV___=$___MCPOP___();echo $___TOSTR___($___TV___);$___MCPUSH___(1);';
            case VmOp::HALT:     return '$___RETSET___=true;$___RET___=null;break 2;';
            case VmOp::ARRAY_MAKE: return '$___TC___=$___INS___[1];$___TARR___=[];for($___TI___=0;$___TI___<$___TC___;$___TI___++){$___TARR___[]=$___MCPOP___();}$___TARR___=array_reverse($___TARR___);foreach($___TARR___ as $___TI___=>$___TV___){if(is_array($___TV___)&&($___TV___[0]??\'\')===\'__vmrefel__\'){$___TRN___=(string)$___TV___[1];if(!array_key_exists($___TRN___,$___VARS___)){$___VARS___[$___TRN___]=null;}$___TARR___[$___TI___]=&$___VARS___[$___TRN___];}}$___MCPUSH___($___TARR___);';
            case VmOp::ARRAY_KV: return '$___TC___=$___INS___[1];$___TARR___=[];$___TPAIRS___=[];for($___TI___=0;$___TI___<$___TC___;$___TI___++){$___TK___=$___MCPOP___();$___TV___=$___MCPOP___();$___TPAIRS___[]=[$___TK___,$___TV___];}$___TPAIRS___=array_reverse($___TPAIRS___);foreach($___TPAIRS___ as $___TP___){$___TV___=$___TP___[1];if(is_array($___TV___)&&($___TV___[0]??\'\')===\'__vmrefel__\'){$___TRN___=(string)$___TV___[1];if(!array_key_exists($___TRN___,$___VARS___)){$___VARS___[$___TRN___]=null;}if($___TP___[0]===null){$___TARR___[]=&$___VARS___[$___TRN___];}else{$___TARR___[$___TP___[0]]=&$___VARS___[$___TRN___];}}elseif($___TP___[0]===null){$___TARR___[]=$___TV___;}else{$___TARR___[$___TP___[0]]=$___TV___;}}$___MCPUSH___($___TARR___);';
            case VmOp::INDEX_GET: return '$___TK___=$___MCPOP___();$___TARR___=$___MCPOP___();$___MCPUSH___($___IDXGET___($___TARR___,$___TK___));';
            // 字符串基值必须保持字符串语义（$s[0] = $c 原位替换字节），不能当成非数组强转 []；
            // 否则 Salt::identifier 的 $id[0]=... 会把哈希串改写成数组 [0=>...]，拼接出 '_Array'。
            case VmOp::INDEX_SET: return '$___TV___=$___MCPOP___();$___TK___=$___MCPOP___();$___TARR___=$___MCPOP___();if(is_string($___TARR___)){$___TARR___[$___TK___]=$___TV___;}elseif(is_array($___TARR___)){$___TARR___[$___TK___]=$___TV___;}elseif(is_object($___TARR___)){$___TARR___->$___TK___=$___TV___;}else{$___TARR___=[];$___TARR___[$___TK___]=$___TV___;}$___MCPUSH___($___TARR___);';
            case VmOp::COUNT:    return '$___TARR___=$___MCPOP___();$___MCPUSH___(is_countable($___TARR___)?count($___TARR___):0);';
            case VmOp::ARRAY_PUSH:return '$___TV___=$___MCPOP___();$___TARR___=$___MCPOP___();if(is_array($___TARR___)){$___TARR___[]=$___TV___;}$___MCPUSH___($___TARR___);';
                        case VmOp::ARRAY_SPREAD: return <<<'PHP'
$___TS___=$___MCPOP___();$___TD___=$___MCPOP___();if(!is_array($___TD___)){$___TD___=[];}if(!is_array($___TS___)&&!$___TS___ instanceof \Traversable){throw new \Error('Only arrays and Traversables can be unpacked');}foreach($___TS___ as $___TK___=>$___TV___){if(is_int($___TK___)){$___TD___[]=$___TV___;}else{$___TD___[$___TK___]=$___TV___;}}$___MCPUSH___($___TD___);
PHP;
            // 变量专用自增码 PRE_INC/PRE_DEC/POST_INC/POST_DEC（80–83）已精简移除，
            // 编译器改用基础栈指令复合序列（见 VmIncTrait::emitIncDec），此处不再有对应 handler。
            // SCALL：LSB / 转发标记解析（static:: → called 栈顶；self::/parent::
            // 方法转发 → 查找类=FB、called class 保持栈顶——与 runtime.php 同语义），
            // called class 入栈后执行（try/finally 保证异常安全弹出）。
            // 异常表一并透传（classET）：静态方法内的 try/catch 由本段自己分发。
            case VmOp::SCALL:    return '$___TARGC___=$___INS___[3];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TCLS___=$___INS___[1];$___TM___=$___INS___[2];$___TFWD___=false;if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tself:",7)===0){$___TCLS___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,7)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tpar:",6)===0){$___TBSC___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,6)));$___TPCLS___=(class_exists($___TBSC___)||interface_exists($___TBSC___))?get_parent_class($___TBSC___):false;$___TCLS___=$___TPCLS___?:substr($___TCLS___,6);}if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00lsb:",5)===0){$___TCLS___=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,5)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00fwd:",5)===0){$___TFWD___=true;$___TCLS___=substr($___TCLS___,5);}$___TCLS___=$___RCLS___($___TCLS___);$___TMO___=$___MO___($___TCLS___,$___TM___);if($___TMO___!==null){if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___TSP___=$___P___[\'classParams\'][$___TMO___][$___TM___]??[];[$___TARGS___,$___TREFS___]=$___BINDARGS___($___TARGS___,$___TSP___,$___VARS___);$___TARGS___=$___PAD___($___TSP___,$___TARGS___);$___EMPTYV___=($___THIS___!==null)?[\'$this\'=>$___THIS___]:[];$___CALLEDCLS___[]=$___TFWD___?(($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:$___TCLS___):$___TCLS___;try{$___TR___=$___RUN___($___P___[\'classes\'][$___TMO___][\'methods\'][$___TM___],$___EMPTYV___,$___THIS___,$___TARGS___,false,$___P___[\'classET\'][$___TMO___][$___TM___] ?? null);}finally{array_pop($___CALLEDCLS___);}foreach($___TREFS___ as $___TI___=>$___TMM___){if(array_key_exists($___TMM___[1],$___EMPTYV___)){$___VARS___[$___TMM___[0]]=$___EMPTYV___[$___TMM___[1]];}}$___MCPUSH___($___TR___);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}}elseif(is_string($___TCLS___)&&class_exists($___TCLS___)&&method_exists($___TCLS___,$___TM___)){$___TARGS___=$___FIXREF___($___TARGS___,$___TCLS___,$___TM___,$___VARS___);if($___THIS___!==null&&$___THIS___ instanceof $___TCLS___&&!(new \ReflectionMethod($___TCLS___,$___TM___))->isStatic()){$___RMOBJ___=new \ReflectionMethod($___TCLS___,$___TM___);$___RMOBJ___->setAccessible(true);$___MCPUSH___($___RMOBJ___->invoke($___THIS___,...$___TARGS___));}else{$___RMOBJ___=new \ReflectionMethod($___TCLS___,$___TM___);$___RMOBJ___->setAccessible(true);$___MCPUSH___($___RMOBJ___->isStatic()?$___RMOBJ___->invokeArgs(null,$___TARGS___):$___RMOBJ___->invokeArgs($___THIS___,$___TARGS___));}}elseif(is_string($___TCLS___)&&class_exists($___TCLS___)&&method_exists($___TCLS___,\'__callStatic\')){$___TARGS___=$___FIXREF___($___TARGS___,$___TCLS___,$___TM___,$___VARS___);$___MCPUSH___(call_user_func_array([$___TCLS___,$___TM___],$___TARGS___));}else{$___cso=$___MO___($___TCLS___,\'__callStatic\');if($___cso!==null){$___cssp=$___P___[\'classParams\'][$___cso][\'__callStatic\']??[];$___csargs=$___PAD___($___cssp,[$___TM___,$___TARGS___]);$___CALLEDCLS___[]=$___TCLS___;try{$___MCPUSH___($___RUN___($___P___[\'classes\'][$___cso][\'methods\'][\'__callStatic\'],[],null,$___csargs,false,$___P___[\'classET\'][$___cso][\'__callStatic\'] ?? null));}finally{array_pop($___CALLEDCLS___);}}elseif(is_string($___TCLS___)&&class_exists($___TCLS___)){throw new \Error("Call to undefined method {$___TCLS___}::{$___TM___}()");}else{throw new \Error("Class \"".(is_string($___TCLS___)?$___TCLS___:gettype($___TCLS___))."\" not found");}}';
            // SCALL_VAR：动态方法名静态调用 C::$m() / self::$m() / static::$m()。
            // LSB / 转发标记与 called-class 压栈同 SCALL；异常表透传同 SCALL。
            case VmOp::SCALL_VAR: return '$___TARGC___=$___INS___[2];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TCLS___=$___INS___[1];$___TM___=$___MCPOP___();$___TFWD___=false;if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tself:",7)===0){$___TCLS___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,7)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tpar:",6)===0){$___TBSC___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,6)));$___TPCLS___=(class_exists($___TBSC___)||interface_exists($___TBSC___))?get_parent_class($___TBSC___):false;$___TCLS___=$___TPCLS___?:substr($___TCLS___,6);}if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00lsb:",5)===0){$___TCLS___=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,5)));}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00fwd:",5)===0){$___TFWD___=true;$___TCLS___=substr($___TCLS___,5);}$___TCLS___=$___RCLS___($___TCLS___);$___TMO___=is_string($___TM___)?$___MO___($___TCLS___,$___TM___):null;if($___TMO___!==null){if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___TSP___=$___P___[\'classParams\'][$___TMO___][$___TM___]??[];[$___TARGS___,$___TREFS___]=$___BINDARGS___($___TARGS___,$___TSP___,$___VARS___);$___TARGS___=$___PAD___($___TSP___,$___TARGS___);$___EMPTYV___=($___THIS___!==null)?[\'$this\'=>$___THIS___]:[];$___CALLEDCLS___[]=$___TFWD___?(($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:$___TCLS___):$___TCLS___;try{$___TR___=$___RUN___($___P___[\'classes\'][$___TMO___][\'methods\'][$___TM___],$___EMPTYV___,$___THIS___,$___TARGS___,false,$___P___[\'classET\'][$___TMO___][$___TM___] ?? null);}finally{array_pop($___CALLEDCLS___);}foreach($___TREFS___ as $___TI___=>$___TMM___){if(array_key_exists($___TMM___[1],$___EMPTYV___)){$___VARS___[$___TMM___[0]]=$___EMPTYV___[$___TMM___[1]];}}$___MCPUSH___($___TR___);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}}elseif(is_string($___TCLS___)&&is_string($___TM___)&&class_exists($___TCLS___)&&method_exists($___TCLS___,$___TM___)){$___TARGS___=$___FIXREF___($___TARGS___,$___TCLS___,$___TM___,$___VARS___);if($___THIS___!==null&&$___THIS___ instanceof $___TCLS___&&!(new \ReflectionMethod($___TCLS___,$___TM___))->isStatic()){$___RMOBJ___=new \ReflectionMethod($___TCLS___,$___TM___);$___RMOBJ___->setAccessible(true);$___MCPUSH___($___RMOBJ___->invoke($___THIS___,...$___TARGS___));}else{$___RMOBJ___=new \ReflectionMethod($___TCLS___,$___TM___);$___RMOBJ___->setAccessible(true);$___MCPUSH___($___RMOBJ___->isStatic()?$___RMOBJ___->invokeArgs(null,$___TARGS___):$___RMOBJ___->invokeArgs($___THIS___,$___TARGS___));}}elseif(is_string($___TCLS___)&&is_string($___TM___)&&class_exists($___TCLS___)&&method_exists($___TCLS___,\'__callStatic\')){$___TARGS___=$___FIXREF___($___TARGS___,$___TCLS___,$___TM___,$___VARS___);$___MCPUSH___(call_user_func_array([$___TCLS___,$___TM___],$___TARGS___));}else{$___cso=$___MO___($___TCLS___,\'__callStatic\');if($___cso!==null){$___cssp=$___P___[\'classParams\'][$___cso][\'__callStatic\']??[];$___csargs=$___PAD___($___cssp,[$___TM___,$___TARGS___]);$___CALLEDCLS___[]=$___TCLS___;try{$___MCPUSH___($___RUN___($___P___[\'classes\'][$___cso][\'methods\'][\'__callStatic\'],[],null,$___csargs,false,$___P___[\'classET\'][$___cso][\'__callStatic\'] ?? null));}finally{array_pop($___CALLEDCLS___);}}elseif(is_string($___TCLS___)&&class_exists($___TCLS___)){throw new \Error("Call to undefined method {$___TCLS___}::{$___TM___}()");}else{throw new \Error("Class \"".(is_string($___TCLS___)?$___TCLS___:gettype($___TCLS___))."\" not found");}}';
            case VmOp::INSTANCEOF: return '$___TV___=$___MCPOP___();$___MCPUSH___($___INSTOF___($___TV___,$___INS___[1]));';
            // INSTANCEOF_V：动态类名 instanceof（$o instanceof $n）——右值运行期求值。
            // 对象右值取其类名（PHP 语义）；非字符串/对象抛 TypeError。
            case VmOp::INSTANCEOF_V: return '$___TCLS___=$___MCPOP___();if(is_object($___TCLS___)){$___TCLS___=get_class($___TCLS___);}elseif(!is_string($___TCLS___)){throw new \TypeError(\'instanceof expects a string or an object\');}$___TV___=$___MCPOP___();$___MCPUSH___($___INSTOF___($___TV___,$___TCLS___));';
            // LSB_BIND：static::$p——按 called class 解析声明该属性的类（沿继承链
            // 向上找已初始化槽位），把别名帧槽 "\x01lsb:prop" 绑为该共享帧槽位引用。
            case VmOp::LSB_BIND: return <<<'PHP'
$___REALO___=is_object($___THIS___)&&get_class($___THIS___)!=='stdClass';
$___TC___=$___REALO___?(string)($___VARS___["\x01calledcls"]??get_class($___THIS___)):(($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??''));
$___PNM___=(string)$___INS___[1];
// CPV 真实类对象/方法：静态属性本体在真实 PHP 类上（不在单文件 $GFRAME 内），
// 直接经按类缓存的绑定闭包取 static::$prop 引用，支持继承共享与子类重写并写穿。
if(is_string($___TC___)&&$___TC___!==''&&(!is_object($___THIS___)||get_class($___THIS___)!=='stdClass')&&class_exists($___TC___)){
    static $___LSBRFC___=[];
    $___RK___=$___TC___.'::'.$___PNM___;
    if(!isset($___LSBRFC___[$___RK___])){$___LSBRFC___[$___RK___]=\Closure::bind(function &()use($___PNM___){return static::$$___PNM___;},null,$___TC___);}
    $___LSRF___=$___LSBRFC___[$___RK___];
    $___VARS___["\x01lsb:".$___PNM___]=&$___LSRF___();
}else{
    $___TN___="\x01sp:".$___TC___.":".$___PNM___;$___TG___=0;
    while(!array_key_exists($___TN___,$___GFRAME___)&&$___TG___++<64){$___TP___=$___P___['classParents'][$___TC___]??null;if(!is_string($___TP___)||$___TP___===''){break;}$___TC___=$___TP___;$___TN___="\x01sp:".$___TC___.":".$___PNM___;}
    if(!array_key_exists($___TN___,$___GFRAME___)){$___GFRAME___[$___TN___]=null;}$___VARS___["\x01lsb:".$___PNM___]=&$___GFRAME___[$___TN___];
}
PHP;
            case VmOp::LSB_CLASS: return '$___MCPUSH___(($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):\x27\x27)));';
            case VmOp::SPROP:    return <<<'PHP'
$___TCLS___=$___INS___[1];$___TPR___=$___INS___[2];
if(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tself:",7)===0){
    $___TCLS___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,7)));
}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00tpar:",6)===0){
    $___TBSC___=(string)($___VARS___["\x01selfcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,6)));
    $___TPCLS___=(class_exists($___TBSC___)||interface_exists($___TBSC___))?get_parent_class($___TBSC___):false;
    $___TCLS___=$___TPCLS___?:substr($___TCLS___,6);
}elseif(is_string($___TCLS___)&&strncmp($___TCLS___,"\x00lsb:",5)===0){
    $___TCLS___=($___CALLEDCLS___!==[])?$___CALLEDCLS___[count($___CALLEDCLS___)-1]:(string)($___VARS___["\x01calledcls"]??(is_object($___THIS___)?get_class($___THIS___):substr($___TCLS___,5)));
}
$___TCK___=$___TCLS___;
if(!isset($___P___['classes'][$___TCK___])&&is_string($___TCK___)&&strpos($___TCK___,'\\')!==false){
    $___TKS___=substr($___TCK___,strrpos($___TCK___, '\\')+1);
    if(isset($___P___['classes'][$___TKS___])){$___TCK___=$___TKS___;}
}
$___TCO___=$___CCO___($___TCK___,$___TPR___);
if($___TCO___!==null){
    $___TCS___=$___P___['classes'][$___TCO___]['consts'][$___TPR___];
    $___EMPTYV___=[];
    $___MCPUSH___(($___TCS___===null)?null:$___RUN___($___TCS___,$___EMPTYV___,null,[]));
}elseif(is_string($___TCLS___)&&(class_exists($___TCLS___)||interface_exists($___TCLS___)||trait_exists($___TCLS___))){
    $___TRP___=new \ReflectionClass($___TCLS___);
    if($___TRP___->hasConstant($___TPR___)){
        $___TRC___=$___TRP___->getReflectionConstant($___TPR___);
        $___MCPUSH___($___TRC___?$___TRC___->getValue():constant($___TCLS___.'::'.$___TPR___));
    }else{
        $___TPS___=$___TRP___->getStaticProperties();$___TPN___=ltrim((string)$___TPR___,'$');
        $___MCPUSH___(array_key_exists($___TPN___,$___TPS___)?$___TPS___[$___TPN___]:null);
    }
}elseif(defined($___TCLS___.'::'.$___TPR___)){
    $___MCPUSH___(constant($___TCLS___.'::'.$___TPR___));
}else{$___MCPUSH___(null);}
PHP;
            case VmOp::ISSET_:    return '$___TNK___=$___INS___[2];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);$___TFOUND___=false;$___TV___=$___PATHGET___($___VARS___,$___INS___[1],$___TKEYS___,$___TFOUND___);$___MCPUSH___($___TFOUND___&&$___TV___!==null);';
            case VmOp::EMPTY_:    return '$___TNK___=$___INS___[2];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);$___TFOUND___=false;$___TV___=$___PATHGET___($___VARS___,$___INS___[1],$___TKEYS___,$___TFOUND___);$___MCPUSH___((!$___TFOUND___)||$___TV___==false);';
            case VmOp::EMPTY_ANY: return '$___EV___=$___MCPOP___();$___MCPUSH___(empty($___EV___));';
            case VmOp::UNSET_: return <<<'PHP'
$___TNK___=$___INS___[2];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);
if($___INS___[1]==='$GLOBALS'){if($___TNK___===1){unset($GLOBALS[$___TKEYS___[0]]);}}
elseif($___TNK___===0){unset($___VARS___[$___INS___[1]]);}
else{
    $___TREF___=&$___VARS___[$___INS___[1]];$___TOK___=true;static $___URFC___=[];static $___UUC___=[];
    for($___TI___=0;$___TI___<$___TNK___-1;$___TI___++){
        $___TK___=$___TKEYS___[$___TI___];
        if(is_array($___TREF___)){if(isset($___TREF___[$___TK___])){$___TREF___=&$___TREF___[$___TK___];}else{$___TOK___=false;break;}}
        elseif(is_object($___TREF___)){
            $___UC___=get_class($___TREF___);
            if(!array_key_exists($___UC___,$___URFC___)){$___URFC___[$___UC___]=(new \ReflectionClass($___UC___))->isInternal()?null:\Closure::bind(function &($___PO___,$___PK___){return $___PO___->$___PK___;},null,$___UC___);}
            if($___URFC___[$___UC___]===null){$___TREF___=&$___TREF___->$___TK___;}else{$___URF___=$___URFC___[$___UC___];$___TREF___=&$___URF___($___TREF___,$___TK___);}
        }
        else{$___TOK___=false;break;}
    }
    if($___TOK___){
        $___TLK___=$___TKEYS___[$___TNK___-1];
        if(is_array($___TREF___)){unset($___TREF___[$___TLK___]);}
        elseif(is_object($___TREF___)){
            $___UC2___=get_class($___TREF___);
            if(!array_key_exists($___UC2___,$___UUC___)){$___UUC___[$___UC2___]=(new \ReflectionClass($___UC2___))->isInternal()?null:\Closure::bind(function($___PO___,$___PK___){unset($___PO___->$___PK___);},null,$___UC2___);}
            if($___UUC___[$___UC2___]===null){unset($___TREF___->$___TLK___);}else{$___UFN___=$___UUC___[$___UC2___];$___UFN___($___TREF___,$___TLK___);}
        }
    }
}
PHP;
            case VmOp::EXIT_:     return '$___TV___=$___MCPOP___();if(is_int($___TV___)){exit($___TV___);}if(is_string($___TV___)){echo $___TV___;}exit(0);';
            case VmOp::EXIT_VOID: return 'exit(0);';
            case VmOp::PHPRUN:    return '$___TARGC___=$___INS___[1];$___TCODE2___=null;for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TCODE2___=$___MCPOP___();}if(is_array($___VARS___)){extract($___VARS___);}' . $this->phprunGlobalBind() . 'eval($___TCODE2___);';
            // include（构建期内嵌）：嵌入段与当前帧【共享变量表】（PHP 包含作用域语义：
            // 被包含文件能看到 includer 的变量，其新变量在返回后也对 includer 可见）。
            // once=1 且同一 embed 已执行过 → 直接压 true 跳过。
            case VmOp::INCLUDE_EMBED: return '$___TE___=$___INS___[1];if($___INS___[2]&&isset($___INCTRACK___[$___TE___])){$___MCPUSH___(true);}else{$___INCTRACK___[$___TE___]=true;$___MCPUSH___($___RUN___($___P___[\'embeds\'][$___TE___]??[],$___VARS___,$___THIS___,[],$___ISG___,$___P___[\'embedET\'][$___TE___] ?? null));}';
            // include（运行期真实包含）：路径弹栈；flags bit0=once bit1=require。
            // 经"帧变量表 ⇄ 真实局部变量"双向桥接保住作用域：先把帧变量导出为
            // 真实局部变量（被包含文件可见），快照后真实 include/require，再把
            // 新增/被修改的变量差分捕获回帧表（get_defined_vars 键名无 $ 前缀）。
            case VmOp::INCLUDE_RT: return <<<'PHP'
$___TFl___=$___INS___[1];$___IPTH___=(string)$___MCPOP___();$___TRP___=realpath($___IPTH___);if($___TRP___===false&&!empty($___P___['srcBase'])){$___TCAND___=rtrim((string)$___P___['srcBase'],'/\\').'/'.$___IPTH___;if(is_file($___TCAND___)){$___IPTH___=$___TCAND___;}}
$___IRETV___=true;$___EOBJ___=(isset($___VARS___['$this'])&&is_object($___VARS___['$this']))?$___VARS___['$this']:null;
$___BRG___=function()use($___TFl___,$___IPTH___,&$___VARS___,&$___IRETV___){
foreach($___VARS___ as $___IKEY___=>$___IVAL___){if(!is_string($___IKEY___)||$___IKEY___===''||$___IKEY___[0]!=='$'||$___IKEY___==='$GLOBALS'||$___IKEY___==='$this'){continue;}$___INM___=substr($___IKEY___,1);$$___INM___=&$___VARS___[$___IKEY___];}
$___ISNAP___=array_fill_keys(array_keys(get_defined_vars()),true);
if(($___TFl___&1)!==0){if(($___TFl___&2)!==0){$___IRETV___=(($___TFl___&4)!==0)?@require_once $___IPTH___:require_once $___IPTH___;}else{$___IRETV___=(($___TFl___&4)!==0)?@include_once $___IPTH___:include_once $___IPTH___;}}else{if(($___TFl___&2)!==0){$___IRETV___=(($___TFl___&4)!==0)?@require $___IPTH___:require $___IPTH___;}else{$___IRETV___=(($___TFl___&4)!==0)?@include $___IPTH___:include $___IPTH___;}}
foreach(get_defined_vars() as $___IKEY___=>$___IVAL___){if(isset($___ISNAP___[$___IKEY___])||$___IKEY___==='this'){continue;}$___VARS___['$'.$___IKEY___]=&$$___IKEY___;}
};
$___BRG___=Closure::bind($___BRG___,$___EOBJ___,null);$___BRG___();$___MCPUSH___($___IRETV___);
PHP;
            // 语句级回退：源码串弹栈，帧变量导出为真实局部变量 → 快照 → eval →
            // 差分写回（与 INCLUDE_RT 桥接同构）。eval 内的函数/类声明进入真实
            // 符号表（PHP 语义：动态编译的声明对后续调用可见）。
            case VmOp::EVAL_STMT: return '$___ES___=$___MCPOP___();$___ESCOPE___=$___MCPOP___();$___EOBJ___=(isset($___VARS___[\'$this\'])&&is_object($___VARS___[\'$this\']))?$___VARS___[\'$this\']:null;$___ESCCLS___=(is_string($___ESCOPE___)&&$___ESCOPE___!==\'\'&&class_exists($___ESCOPE___))?$___ESCOPE___:null;if($___ESCCLS___===null&&is_object($___EOBJ___)){$___ESCCLS___=get_class($___EOBJ___);}if($___ESCCLS___!==null&&(new \\ReflectionClass($___ESCCLS___))->isInternal()){$___ESCCLS___=null;if(is_object($___EOBJ___)&&(new \\ReflectionClass($___EOBJ___))->isInternal()){$___EOBJ___=null;}}Closure::bind(function()use($___ES___,&$___VARS___){foreach($___VARS___ as $___IKEY___=>$___IVAL___){if(!is_string($___IKEY___)||$___IKEY___===\'\'||$___IKEY___[0]!==\'$\'||$___IKEY___===\'$GLOBALS\'||$___IKEY___===\'$this\'){continue;}$___INM___=substr($___IKEY___,1);$$___INM___=&$___VARS___[$___IKEY___];}$___ISNAP___=get_defined_vars();eval($___ES___);foreach(get_defined_vars() as $___IKEY___=>$___IVAL___){if($___IKEY___===\'this\'||$___IKEY___===\'___ES___\'||$___IKEY___===\'___ISNAP___\'){continue;}if(array_key_exists($___IKEY___,$___ISNAP___)){continue;}$___VARS___[\'$\'.$___IKEY___]=&$$___IKEY___;}},$___EOBJ___,$___ESCCLS___)();';
            // 原生函数间接调用：nativeIdx 索引 natTbl（构建期生成的函数名表），
            // 经 $___CALLFN___ 分发（保留高阶函数回调包装语义）。
            // refMask（第 3 操作数）标记 by-ref 参数位：对应实参是 PUSH_REF 压入的
            // 引用句柄，运行期绑定为帧变量真实引用后传入（sort/usort/array_push 等）。
            case VmOp::CALL_NATIVE: return '$___TARGC___=$___INS___[2];$___TARGS___=[];for($___TI___=0;$___TI___<$___TARGC___;$___TI___++){$___TARGS___[]=$___MCPOP___();}$___TARGS___=array_reverse($___TARGS___);$___TRM___=$___INS___[3]??0;$___TARGS___=$___BINDNATIVE___($___TARGS___,$___TRM___,$___VARS___);if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___VARS___)){$___GFRAME___[$___TK___]=$___VARS___[$___TK___];}}}$___MCPUSH___($___CALLFN___((int)$___INS___[1],$___TARGS___,$___VARS___));if($___ISG___&&!empty($___P___[\'globals\'])){foreach($___P___[\'globals\'] as $___TG___){$___TK___=\'$\'.$___TG___;if(array_key_exists($___TK___,$___GFRAME___)){$___VARS___[$___TK___]=$___GFRAME___[$___TK___];}}}';
            case VmOp::CAST_INT:    return '$___TV___=$___MCPOP___();$___MCPUSH___((int)$___TV___);';
            case VmOp::CAST_FLOAT:  return '$___TV___=$___MCPOP___();$___MCPUSH___((float)$___TV___);';
            case VmOp::CAST_STRING: return '$___TV___=$___MCPOP___();$___MCPUSH___($___TOSTR___($___TV___));';
            case VmOp::CAST_BOOL:   return '$___TV___=$___MCPOP___();$___MCPUSH___((bool)$___TV___);';
            case VmOp::CAST_ARRAY:  return '$___TV___=$___MCPOP___();$___MCPUSH___((array)$___TV___);';
            case VmOp::CAST_OBJECT: return '$___TV___=$___MCPOP___();$___MCPUSH___((object)$___TV___);';
            case VmOp::PUSH_GLOBALS: return '$___MCPUSH___($GLOBALS);';
            case VmOp::GLOBALS_SET:  return '$___TV___=$___MCPOP___();$___TK___=$___MCPOP___();$GLOBALS[$___TK___]=$___TV___;$___MCPOP___();';
            case VmOp::GLOBAL_REF:  return '$___TN___=$___INS___[1];if(!array_key_exists($___TN___,$___GFRAME___)){$___GFRAME___[$___TN___]=null;}$___VARS___[$___TN___]=&$___GFRAME___[$___TN___];';
            case VmOp::DEFINE:      return '$___TV___=$___MCPOP___();define($___INS___[1],$___TV___);';
            case VmOp::CONST_FETCH: return <<<'PHP'
if($___INS___[1]==='__awa_rt_file_magic__'||$___INS___[1]==='__awa_rt_dir_magic__'){$___RTF___=preg_replace('/\(\d+\) : eval\(\)\'d code.*$/s','',__FILE__);$___MCPUSH___($___INS___[1]==='__awa_rt_file_magic__'?$___RTF___:dirname($___RTF___));}else{$___CK___=$___INS___[1];if(!defined($___CK___)&&($___kp___=strrpos($___CK___,'\\'))!==false){$___ks___=substr($___CK___,$___kp___+1);if(defined($___ks___)){$___CK___=$___ks___;}}$___MCPUSH___(defined($___CK___)?constant($___CK___):null);}
PHP;
            // —— 异常处理（try/catch/finally 真编译）—— 与 runtime.php 参考运行期同语义 ——
            case VmOp::THROW:         return '$___XTH___=$___MCPOP___();throw $___XTH___;';
            // 解包实参 ...$arr：弹栈顶数组，压入解包标记（由随后 CALL 等展平）
            case VmOp::ARG_SPREAD:   return '$___SPD___=$___MCPOP___();$___MCPUSH___([\'__vmspread__\',is_array($___SPD___)?$___SPD___:(is_object($___SPD___)?get_object_vars($___SPD___):(array)$___SPD___)]);';
            case VmOp::ARG_NAMED:   return '$___NV___=$___MCPOP___();$___MCPUSH___([\'__vmnamed__\',$___INS___[1],$___NV___]);';
            // —— 引用赋值（=& 别名族）—— 与 runtime.php 参考运行期逐行同语义 ——
            case VmOp::MAKE_REF:     return '$___TDN___=$___INS___[1];$___TSN___=$___INS___[2];if(!array_key_exists($___TSN___,$___VARS___)){$___VARS___[$___TSN___]=null;}$___VARS___[$___TDN___]=&$___VARS___[$___TSN___];';
            // 基值是数组（或 null/未定义，自动 vivify 为数组）时绑真实元素引用；
            // 基值是字符串等非数组（如闭包调用投机引用实参把字符串下标 $s[0] 当左值）时，
            // 绝不能把原字符串重置成 []，只在临时槽放元素值副本（非引用形参按值读取结果正确，
            // 原字符串保持不变——原生对非引用形参同样不改原串）。
            case VmOp::MAKE_REF_EL:  return '$___TDN___=$___INS___[1];$___TBN___=$___INS___[2];$___TK___=$___MCPOP___();if(!array_key_exists($___TBN___,$___VARS___)||$___VARS___[$___TBN___]===null){$___VARS___[$___TBN___]=[];}if(is_array($___VARS___[$___TBN___])){if(!array_key_exists($___TK___,$___VARS___[$___TBN___])){$___VARS___[$___TBN___][$___TK___]=null;}$___VARS___[$___TDN___]=&$___VARS___[$___TBN___][$___TK___];}else{$___TV___=$___VARS___[$___TBN___];$___VARS___[$___TDN___]=is_string($___TV___)?(string)($___TV___[$___TK___]??\'\'):null;}';
            case VmOp::MAKE_REF_PROP:return '$___TDN___=$___INS___[1];$___TPN___=$___INS___[2];$___TO___=$___MCPOP___();if(!is_object($___TO___)){break;}static $___PMRC___=[];$___PMC___=get_class($___TO___);if(!isset($___PMRC___[$___PMC___])){$___PMRC___[$___PMC___]=(new \\ReflectionClass($___PMC___))->isInternal()?1:\\Closure::bind(function &($___PO___,$___PK___){if(!\\property_exists($___PO___,$___PK___)){$___PO___->$___PK___=null;}return $___PO___->$___PK___;},null,$___PMC___);}if($___PMRC___[$___PMC___]===1){$___VARS___[$___TDN___]=&$___TO___->$___TPN___;}else{$___PMF___=$___PMRC___[$___PMC___];$___VARS___[$___TDN___]=&$___PMF___($___TO___,$___TPN___);}';
            case VmOp::MAKE_REF_APPEND:return '$___TDN___=$___INS___[1];$___TBN___=$___INS___[2];if(!array_key_exists($___TBN___,$___VARS___)||!is_array($___VARS___[$___TBN___])){$___VARS___[$___TBN___]=[];}$___VARS___[$___TBN___][]=null;end($___VARS___[$___TBN___]);$___TAK___=key($___VARS___[$___TBN___]);$___VARS___[$___TDN___]=&$___VARS___[$___TBN___][$___TAK___];';
            case VmOp::EX_FINALLY_ENTER: return '$___INFINALLY___=true;';
            case VmOp::EX_FINALLY_END:
                // finally 收尾：按 pending（待重抛）与 ctl（延后返回）收束；无则顺序落下。
                return '$___INFINALLY___=false;'
                    . 'if($___PENDING___!==null){$___XPE___=$___PENDING___;$___PENDING___=null;throw $___XPE___;}'
                    . '$___XT___=$___VARS___["\x01ctl"]??0;'
                    . 'if($___XT___===1){$___RET___=$___VARS___["\x01retv"]??null;$___RETSET___=true;break 2;}'
                    . 'elseif($___XT___===2){$___RET___=null;$___RETSET___=true;break 2;}';

            // v1.2.0：6 个参数化 opcode 的 handler 已迁移到 paramFamilyBody($fam)，
            // 由动态 ISA 计划生成 case 标签与排列；此处不再保留静态分派
            // （参数化 opcode 的逻辑编号按 salt 变化，无法用固定 case 常量匹配）。
        }
        if (isset($bin[$logical])) {
            $expr = $bin[$logical];
            return '$___TB___=$___MCPOP___();$___TA___=$___MCPOP___();$___MCPUSH___(' . $expr . ');';
        }
        return '';
    }

    /**
     * v1.2.0 动态 ISA：为某个「参数化 opcode 族」生成运行期 handler。
     *
     * case 标签取自本次构建 ISA 计划给旧 opcode 分配的 sub-id（全局唯一、
     * 非连续、按 salt 洗牌），case 排列同样按计划洗牌；编译端 VmIsa::rewriteInstr
     * 用同一个计划写入指令操作数，两端天然对齐，不依赖任何跨产物静态表。
     *
     * bin/un/cast 三族用「弹栈前缀 + 表达式表」直接按计划生成；inc/var/arr
     * 三族保留原有子操作代码块，仅在拼接后用 strtr 一次性重写 case 标签
     * （strtr 最长键优先且不做连锁替换，动态 sub-id 不会二次命中）。
     */
    private function paramFamilyBody(string $fam): string
    {
        $bin = [
            VmOp::ADD => '($___TA___+$___TB___)', VmOp::SUB => '($___TA___-$___TB___)', VmOp::MUL => '($___TA___*$___TB___)',
            VmOp::DIV => '($___DIV___($___TA___,$___TB___))', VmOp::MOD => '($___MOD___($___TA___,$___TB___))', VmOp::POW => '($___TA___**$___TB___)',
            VmOp::CONCAT => '($___TOSTR___($___TA___).$___TOSTR___($___TB___))', VmOp::BW_AND => '($___TA___&$___TB___)', VmOp::BW_OR => '($___TA___|$___TB___)', VmOp::BW_XOR => '($___TA___^$___TB___)',
            VmOp::BW_SHL => '($___TA___<<$___TB___)', VmOp::BW_SHR => '($___TA___>>$___TB___)', VmOp::EQ => '($___TA___==$___TB___)', VmOp::NE => '($___TA___!=$___TB___)',
            VmOp::LT => '($___TA___<$___TB___)', VmOp::GT => '($___TA___>$___TB___)', VmOp::LE => '($___TA___<=$___TB___)', VmOp::GE => '($___TA___>=$___TB___)',
            VmOp::IDENT => '($___TA___===$___TB___)', VmOp::NIDENT => '($___TA___!==$___TB___)', VmOp::SPACESHIP => '($___TA___<=>$___TB___)', VmOp::BOOL_AND => '($___TA___&&$___TB___)', VmOp::BOOL_OR => '($___TA___||$___TB___)', VmOp::BOOL_XOR => '(((bool)$___TA___)!==((bool)$___TB___))',
        ];
        // 旧 case 下标 -> 本次构建的 sub-id（仅 inc/var/arr 需要）
        $labelMap = [];
        $refs = ['inc' => VmIsa::INC, 'var' => VmIsa::VAR, 'arr' => VmIsa::ARR];
        if (isset($refs[$fam])) {
            foreach ($refs[$fam] as $i => $op) {
                $labelMap['case ' . $i . ':'] = 'case ' . $this->isa->subId($op) . ':';
            }
        }
        if ($fam === 'bin') {
                $arms = [];
                foreach ($this->isa->members('bin') as $op) {
                    if (!isset($bin[$op])) { continue; }
                    $arms[] = 'case ' . $this->isa->subId($op) . ':$___MCPUSH___(' . $bin[$op] . ');break;';
                }
                return '$___TB___=$___MCPOP___();$___TA___=$___MCPOP___();switch($___INS___[1]){' . implode('', $arms) . '}';
                    } elseif ($fam === 'un') {
                $un = [VmOp::NEG => '-', VmOp::BW_NOT => '~', VmOp::BOOL_NOT => '!'];
                $arms = [];
                foreach ($this->isa->members('un') as $op) {
                    $arms[] = 'case ' . $this->isa->subId($op) . ':$___MCPUSH___(' . $un[$op] . '$___TV___);break;';
                }
                return '$___TV___=$___MCPOP___();switch($___INS___[1]){' . implode('', $arms) . '}';
                    } elseif ($fam === 'cast') {
                $cast = [VmOp::CAST_INT => '(int)', VmOp::CAST_FLOAT => '(float)', VmOp::CAST_STRING => '(string)', VmOp::CAST_BOOL => '(bool)', VmOp::CAST_ARRAY => '(array)', VmOp::CAST_OBJECT => '(object)'];
                $arms = [];
                foreach ($this->isa->members('cast') as $op) {
                    $arms[] = 'case ' . $this->isa->subId($op) . ':$___MCPUSH___(' . $cast[$op] . '$___TV___);break;';
                }
                return '$___TV___=$___MCPOP___();switch($___INS___[1]){' . implode('', $arms) . '}';
                    } elseif ($fam === 'inc') {
                // sub-id 0–11 对应 VmIsa::INC 族：0–3 属性，4–7 下标，8–11 简单变量。
                // 变量族（8–11）直接对帧槽执行原生 ++/--，修复字符串字母进位与布尔自增语义。
                return strtr('switch($___INS___[1]){'
                    . 'case 0:$___TOLD___=$___MCPOP___();$___TO___=$___MCPOP___();$___PROPSET___($___TO___,$___INS___[2],$___INC___($___TOLD___,1));$___MCPUSH___($___TOLD___);break;'
                    . 'case 1:$___TOLD___=$___MCPOP___();$___TO___=$___MCPOP___();$___PROPSET___($___TO___,$___INS___[2],$___INC___($___TOLD___,-1));$___MCPUSH___($___TOLD___);break;'
                    . 'case 2:$___TOLD___=$___MCPOP___();$___TO___=$___MCPOP___();$___TC___=$___INC___($___TOLD___,1);$___PROPSET___($___TO___,$___INS___[2],$___TC___);$___MCPUSH___($___TC___);break;'
                    . 'case 3:$___TOLD___=$___MCPOP___();$___TO___=$___MCPOP___();$___TC___=$___INC___($___TOLD___,-1);$___PROPSET___($___TO___,$___INS___[2],$___TC___);$___MCPUSH___($___TC___);break;'
                    . 'case 4:$___TK___=$___MCPOP___();$___TA___=$___MCPOP___();if(is_array($___TA___)){$___TOLD___=$___IDXGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,1);$___TA___[$___TK___]=$___TC___;}elseif(is_object($___TA___)){$___TOLD___=$___PROPGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,1);$___PROPSET___($___TA___,$___TK___,$___TC___);}else{$___TOLD___=null;$___TC___=$___INC___(null,1);}if($___INS___[2]!==\'\'){$___VARS___[$___INS___[2]]=$___TA___;}$___MCPUSH___($___TOLD___);break;'
                    . 'case 5:$___TK___=$___MCPOP___();$___TA___=$___MCPOP___();if(is_array($___TA___)){$___TOLD___=$___IDXGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,-1);$___TA___[$___TK___]=$___TC___;}elseif(is_object($___TA___)){$___TOLD___=$___PROPGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,-1);$___PROPSET___($___TA___,$___TK___,$___TC___);}else{$___TOLD___=null;$___TC___=$___INC___(null,-1);}if($___INS___[2]!==\'\'){$___VARS___[$___INS___[2]]=$___TA___;}$___MCPUSH___($___TOLD___);break;'
                    . 'case 6:$___TK___=$___MCPOP___();$___TA___=$___MCPOP___();if(is_array($___TA___)){$___TOLD___=$___IDXGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,1);$___TA___[$___TK___]=$___TC___;}elseif(is_object($___TA___)){$___TOLD___=$___PROPGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,1);$___PROPSET___($___TA___,$___TK___,$___TC___);}else{$___TOLD___=null;$___TC___=$___INC___(null,1);}if($___INS___[2]!==\'\'){$___VARS___[$___INS___[2]]=$___TA___;}$___MCPUSH___($___TC___);break;'
                    . 'case 7:$___TK___=$___MCPOP___();$___TA___=$___MCPOP___();if(is_array($___TA___)){$___TOLD___=$___IDXGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,-1);$___TA___[$___TK___]=$___TC___;}elseif(is_object($___TA___)){$___TOLD___=$___PROPGET___($___TA___,$___TK___);$___TC___=$___INC___($___TOLD___,-1);$___PROPSET___($___TA___,$___TK___,$___TC___);}else{$___TOLD___=null;$___TC___=$___INC___(null,-1);}if($___INS___[2]!==\'\'){$___VARS___[$___INS___[2]]=$___TA___;}$___MCPUSH___($___TC___);break;'
                    // 8–11：简单变量自增自减（VAR_*）。直接对帧槽执行原生 ++/--，
                    // 经 $___INC___ 保真（int/float/null/bool/string 字母进位/array 抛错）。
                    . 'case 8:$___TN___=$___INS___[2];$___TOLD___=$___VARS___[$___TN___]??null;$___VARS___[$___TN___]=$___INC___($___TOLD___,1);$___MCPUSH___($___TOLD___);break;'
                    . 'case 9:$___TN___=$___INS___[2];$___TOLD___=$___VARS___[$___TN___]??null;$___VARS___[$___TN___]=$___INC___($___TOLD___,-1);$___MCPUSH___($___TOLD___);break;'
                    . 'case 10:$___TN___=$___INS___[2];$___TC___=$___INC___($___VARS___[$___TN___]??null,1);$___VARS___[$___TN___]=$___TC___;$___MCPUSH___($___TC___);break;'
                    . 'case 11:$___TN___=$___INS___[2];$___TC___=$___INC___($___VARS___[$___TN___]??null,-1);$___VARS___[$___TN___]=$___TC___;$___MCPUSH___($___TC___);break;'
                    . '}', $labelMap);
                    } elseif ($fam === 'var') {
                        $uBody = <<<'PHP'
$___TNK___=$___INS___[3];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);
if($___INS___[2]==='$GLOBALS'){if($___TNK___===1){unset($GLOBALS[$___TKEYS___[0]]);}}
elseif($___TNK___===0){unset($___VARS___[$___INS___[2]]);}
else{
    $___TREF___=&$___VARS___[$___INS___[2]];$___TOK___=true;static $___URFC___=[];static $___UUC___=[];
    for($___TI___=0;$___TI___<$___TNK___-1;$___TI___++){
        $___TK___=$___TKEYS___[$___TI___];
        if(is_array($___TREF___)){if(isset($___TREF___[$___TK___])){$___TREF___=&$___TREF___[$___TK___];}else{$___TOK___=false;break;}}
        elseif(is_object($___TREF___)){
            $___UC___=get_class($___TREF___);
            if(!array_key_exists($___UC___,$___URFC___)){$___URFC___[$___UC___]=(new \ReflectionClass($___UC___))->isInternal()?null:\Closure::bind(function &($___PO___,$___PK___){return $___PO___->$___PK___;},null,$___UC___);}
            if($___URFC___[$___UC___]===null){$___TREF___=&$___TREF___->$___TK___;}else{$___URF___=$___URFC___[$___UC___];$___TREF___=&$___URF___($___TREF___,$___TK___);}
        }
        else{$___TOK___=false;break;}
    }
    if($___TOK___){
        $___TLK___=$___TKEYS___[$___TNK___-1];
        if(is_array($___TREF___)){unset($___TREF___[$___TLK___]);}
        elseif(is_object($___TREF___)){
            $___UC2___=get_class($___TREF___);
            if(!array_key_exists($___UC2___,$___UUC___)){$___UUC___[$___UC2___]=(new \ReflectionClass($___UC2___))->isInternal()?null:\Closure::bind(function($___PO___,$___PK___){unset($___PO___->$___PK___);},null,$___UC2___);}
            if($___UUC___[$___UC2___]===null){unset($___TREF___->$___TLK___);}else{$___UFN___=$___UUC___[$___UC2___];$___UFN___($___TREF___,$___TLK___);}
        }
    }
}
PHP;
                        return strtr('switch($___INS___[1]){'
                            . 'case 0:$___TNK___=$___INS___[3];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);$___TFOUND___=false;$___TV___=$___PATHGET___($___VARS___,$___INS___[2],$___TKEYS___,$___TFOUND___);$___MCPUSH___($___TFOUND___&&$___TV___!==null);break;'
                            . 'case 1:$___TNK___=$___INS___[3];$___TKEYS___=[];for($___TI___=0;$___TI___<$___TNK___;$___TI___++){$___TKEYS___[]=$___MCPOP___();}$___TKEYS___=array_reverse($___TKEYS___);$___TFOUND___=false;$___TV___=$___PATHGET___($___VARS___,$___INS___[2],$___TKEYS___,$___TFOUND___);$___MCPUSH___((!$___TFOUND___)||$___TV___==false);break;'
                            . 'case 2:' . trim($uBody) . 'break;}', $labelMap);
                    } elseif ($fam === 'arr') {
                return strtr('switch($___INS___[1]){'
                    . 'case 0:$___TC___=$___INS___[2];$___TARR___=[];for($___TI___=0;$___TI___<$___TC___;$___TI___++){$___TARR___[]=$___MCPOP___();}$___TARR___=array_reverse($___TARR___);foreach($___TARR___ as $___TI___=>$___TV___){if(is_array($___TV___)&&($___TV___[0]??\'\')===\'__vmrefel__\'){$___TRN___=(string)$___TV___[1];if(!array_key_exists($___TRN___,$___VARS___)){$___VARS___[$___TRN___]=null;}$___TARR___[$___TI___]=&$___VARS___[$___TRN___];}}$___MCPUSH___($___TARR___);break;'
                    . 'case 1:$___TC___=$___INS___[2];$___TARR___=[];$___TPAIRS___=[];for($___TI___=0;$___TI___<$___TC___;$___TI___++){$___TK___=$___MCPOP___();$___TV___=$___MCPOP___();$___TPAIRS___[]=[$___TK___,$___TV___];}$___TPAIRS___=array_reverse($___TPAIRS___);foreach($___TPAIRS___ as $___TP___){$___TV___=$___TP___[1];if(is_array($___TV___)&&($___TV___[0]??\'\')===\'__vmrefel__\'){$___TRN___=(string)$___TV___[1];if(!array_key_exists($___TRN___,$___VARS___)){$___VARS___[$___TRN___]=null;}if($___TP___[0]===null){$___TARR___[]=&$___VARS___[$___TRN___];}else{$___TARR___[$___TP___[0]]=&$___VARS___[$___TRN___];}}elseif($___TP___[0]===null){$___TARR___[]=$___TV___;}else{$___TARR___[$___TP___[0]]=$___TV___;}}$___MCPUSH___($___TARR___);break;'
                    . '}', $labelMap);
        }
        return '';
    }

    // ============================================================
    //  编译期控制流平坦化（通用 JMP/JZ/JNZ + 状态变量，不新增专用操作码）
    // ============================================================

    /** @param array<string,mixed> $program */
    /**
     * 生成器标记：把"含 YIELD / YIELD_FROM 的段"在下标 0 插入 GEN_HEAD。
     *
     * 运行期 $RUN 入口凭 [0][0] 识别生成器段，返回原生 Generator 桥而非直接求值
     * （惰性 + send 双向传值 + getReturn）。标记必须早于一切"会移动指令下标"的变换
     * （junk 可插到 0、flatten/stateMachine 会重排），故这些变换一律跳过带标记的段。
     *
     * 注意：段首插指令会把整段 pc 后移 1，段对应异常表里的绝对 pc（区间起止 + 处理器
     * 入口）必须同步 +1，否则 try/catch/finally 路由错位。
     *
     * @param array<string,mixed> $program
     */
    private function markGenerators(array &$program): void
    {
        $isGenOp = static fn ($op): bool => $op === VmOp::YIELD || $op === VmOp::YIELD_FROM;

        // $et 为段对应异常表（引用）；有表则整体 pc +1
        $mark = function (array &$seg, ?array &$et) use ($isGenOp): void {
            if (!is_array($seg) || $seg === [] || !is_array($seg[0] ?? null)) {
                return;
            }
            if (($seg[0][0] ?? null) === VmOp::GEN_HEAD) {
                return;
            }
            $hit = false;
            foreach ($seg as $ins) {
                if (is_array($ins) && $isGenOp($ins[0] ?? null)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return;
            }
            array_unshift($seg, [VmOp::GEN_HEAD]);
            if (is_array($et)) {
                foreach ($et as &$e) {
                    if (is_array($e)) {
                        $e[0] = (int) ($e[0] ?? 0) + 1;
                        $e[1] = (int) ($e[1] ?? 0) + 1;
                        $e[2] = (int) ($e[2] ?? 0) + 1;
                    }
                }
                unset($e);
            }
        };

        if (isset($program['main']) && is_array($program['main'])) {
            $mainET = $program['mainET'] ?? [];
            $mark($program['main'], $mainET);
            $program['mainET'] = $mainET;
        }
        if (!empty($program['funcs']) && is_array($program['funcs'])) {
            foreach ($program['funcs'] as $fn => &$seg) {
                $et = $program['funcET'][$fn] ?? [];
                $mark($seg, $et);
                if ($et !== []) {
                    $program['funcET'][$fn] = $et;
                }
            }
            unset($seg);
        }
        if (!empty($program['classes']) && is_array($program['classes'])) {
            foreach ($program['classes'] as $cn => &$cls) {
                if (empty($cls['methods']) || !is_array($cls['methods'])) {
                    continue;
                }
                foreach ($cls['methods'] as $mn => &$seg) {
                    $et = $program['classET'][$cn][$mn] ?? [];
                    $mark($seg, $et);
                    if ($et !== []) {
                        $program['classET'][$cn][$mn] = $et;
                    }
                }
                unset($seg);
            }
            unset($cls);
        }
        if (!empty($program['embeds']) && is_array($program['embeds'])) {
            foreach ($program['embeds'] as $i => &$seg) {
                $et = $program['embedET'][$i] ?? [];
                $mark($seg, $et);
                if ($et !== []) {
                    $program['embedET'][$i] = $et;
                }
            }
            unset($seg);
        }
    }

    /** 段是否为生成器段（段首 GEN_HEAD） */
    private function isGenSeg($seg): bool
    {
        return is_array($seg) && isset($seg[0]) && is_array($seg[0]) && ($seg[0][0] ?? null) === VmOp::GEN_HEAD;
    }

    private function flattenProgram(array &$program): void
    {
        // 含异常表（try/catch/finally）的段：异常表以绝对 pc 区间记录处理器，
        // 平坦化会重排/插入指令使 pc 失真，故整段不做平坦化（ISA/常量池等不改变 pc 的
        // 混淆层仍生效）。无异常表的段照常平坦化。
        if (!$this->isGenSeg($program['main'] ?? []) && count($program['main'] ?? []) <= self::FLATTEN_CAP && empty($program['mainET'])) {
            $program['main'] = $this->flattenSegment($program['main'] ?? []);
        }
        // 注意：`?? []` 的引用 foreach 是副本、写不回 program，必须先判存在再直接遍历
        if (!empty($program['funcs']) && is_array($program['funcs'])) {
            foreach ($program['funcs'] as $fn => &$seg) {
                if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['funcET'][$fn] ?? [])) {
                    $seg = $this->flattenSegment($seg);
                }
            }
            unset($seg);
        }
        if (!empty($program['classes']) && is_array($program['classes'])) {
            foreach ($program['classes'] as $cname => &$cls) {
                if (!empty($cls['methods']) && is_array($cls['methods'])) {
                    foreach ($cls['methods'] as $mn => &$seg) {
                        if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['classET'][$cname][$mn] ?? [])) {
                            $seg = $this->flattenSegment($seg);
                        }
                    }
                    unset($seg);
                }
            }
            unset($cls);
        }
        // include 嵌入段自包含（相对跳转段内有效），一并平坦化
        if (!empty($program['embeds']) && is_array($program['embeds'])) {
            foreach ($program['embeds'] as $eid => &$seg) {
                if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['embedET'][$eid] ?? [])) {
                    $seg = $this->flattenSegment($seg);
                }
            }
            unset($seg);
        }
    }

    /**
     * 把一段线性指令（相对跳转）重写为状态机：
     *   - 段首是"分发序章"：逐块比较状态变量，匹配则跳到该基本块；都不匹配则落入块 0（入口）。
     *   - 每个基本块末尾：写入"下一基本块 id"到状态变量，再 JMP 回分发序章（idx 0）。
     *   - 分支（JZ/JNZ/JMP）被拆成"设置状态 + JMP 分发"，全部用通用操作码，不引入新指令。
     * 这样逆向者看到的是一堆 PUSH_V/PUSH_C/EQ/JZ/JMP 的乱序流，无法直接线性还原。
     *
     * @param array<int,array<int,mixed>> $code
     * @return array<int,array<int,mixed>>
     */
    private function flattenSegment(array $code): array
    {
        $n = count($code);
        if ($n === 0) {
            return $code;
        }
        $isBranch = static fn ($op): bool => $op === VmOp::JMP || $op === VmOp::JZ || $op === VmOp::JNZ || $op === VmOp::DISPATCH;
        $isTerm = static fn ($op): bool => $op === VmOp::RET || $op === VmOp::RET_VOID
            || $op === VmOp::HALT || $op === VmOp::EXIT_ || $op === VmOp::EXIT_VOID;

        // 若段不以终结指令收尾，补一条 RET。否则像 for(...) 这种"循环后即函数结束"的结构，
        // 其循环退出 JZ 的跳转目标会落在段尾之后；平坦化后该目标无对应基本块，会被错误回退到
        // 入口块，造成死循环。
        if ($n > 0 && !$isTerm($code[$n - 1][0])) {
            $code[] = [VmOp::RET];
            $n = count($code);
        }

        // 1) 计算基本块起点（leaders）
        $leaders = [0];
        for ($i = 0; $i < $n; $i++) {
            $op = $code[$i][0];
            if ($isBranch($op)) {
                $leaders[] = $i + 1 + ($code[$i][1] ?? 0);
            }
            if ($isTerm($op) || $isBranch($op)) {
                $leaders[] = $i + 1;
            }
        }
        $leaders = array_values(array_unique($leaders));
        sort($leaders);
        // 注意必须保留入口基本块 leader 0（x>=0），否则整张状态机会错位。
        $leaders = array_values(array_filter($leaders, static fn ($x): bool => $x >= 0 && $x < $n));

        // 2) 每条指令所属基本块 id（按指令顺序线性划分：遇到 leader 开启新块）
        $blockOf = [];
        $bid = -1;
        for ($i = 0; $i < $n; $i++) {
            if (in_array($i, $leaders, true)) {
                $bid++;
            }
            $blockOf[$i] = $bid;
        }
        $numBlocks = $bid + 1;
        if ($numBlocks <= 1) {
            return $code; // 单块无需平坦化（避免无谓开销）
        }

        // 3) 基本块在原序列中的起点
        $blockStartOrig = [];
        foreach ($blockOf as $i => $b) {
            if (!isset($blockStartOrig[$b])) {
                $blockStartOrig[$b] = $i;
            }
        }

        // 4) 生成新指令流
        $new = [];
        $dispatchJmps = []; // 这些 JMP 的偏移最终固定为"跳回分发（idx 0）"
        // 分发序章：每块 [PUSH_V st, PUSH_C b, EQ, JZ skip, JMP blockStart(b)]
        for ($b = 0; $b < $numBlocks; $b++) {
            $new[] = [VmOp::PUSH_V, self::ST_KEY];
            $new[] = [VmOp::PUSH_C, $b];
            $new[] = [VmOp::EQ];
            $new[] = [VmOp::JZ, 1];          // 不匹配 -> 跳过紧随的 JMP（偏移 1，落到下一块检查 / 块 0）
            $new[] = [VmOp::JMP, 0];          // 匹配 -> 跳到 blockStart(b)（偏移稍后回填）
        }
        $newBlockStart = [];
        for ($b = 0; $b < $numBlocks; $b++) {
            $newBlockStart[$b] = count($new);
            $start = $blockStartOrig[$b];
            $end = ($b + 1 < $numBlocks) ? $blockStartOrig[$b + 1] : $n;
            for ($i = $start; $i < $end; $i++) {
                $ins = $code[$i];
                $op = $ins[0];
                if ($op === VmOp::JMP) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;
                    $new[] = [VmOp::PUSH_C, $tb];
                    $new[] = [VmOp::POP_V, self::ST_KEY];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } elseif ($op === VmOp::JZ) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;   // JZ 跳转目标（条件为假时进入）
                    $fb = $blockOf[$i + 1] ?? 0;                     // 顺序落入（条件为真时进入）
                    // JZ 原语义：条件为假(零) -> 跳转 tb；条件为真 -> 顺序落入 fb
                    $new[] = [VmOp::JZ, 0];            // 占位：条件为假时跳到 tb 分支
                    $jzIdx = count($new) - 1;
                    $new[] = [VmOp::PUSH_C, $fb];      // 条件为真 -> 顺序落入 fb
                    $new[] = [VmOp::POP_V, self::ST_KEY];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                    $tbLabel = count($new);            // tb 分支起点（条件为假）
                    $new[$jzIdx][1] = $tbLabel - ($jzIdx + 1);
                    $new[] = [VmOp::PUSH_C, $tb];      // 条件为假 -> 跳到 tb
                    $new[] = [VmOp::POP_V, self::ST_KEY];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } elseif ($op === VmOp::JNZ) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;
                    $fb = $blockOf[$i + 1] ?? 0;
                    // JNZ：真 -> tb，假 -> fb
                    $new[] = [VmOp::JNZ, 0];           // 占位：跳到 true 分支
                    $jnzIdx = count($new) - 1;
                    $new[] = [VmOp::PUSH_C, $fb];
                    $new[] = [VmOp::POP_V, self::ST_KEY];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                    $trueLabel = count($new);           // true 分支起点
                    $new[$jnzIdx][1] = $trueLabel - ($jnzIdx + 1);
                    $new[] = [VmOp::PUSH_C, $tb];
                    $new[] = [VmOp::POP_V, self::ST_KEY];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } else {
                    $new[] = $ins; // 普通指令 / 终结指令原样保留
                }
            }
        }

        // 5) 回填偏移
        // 序章 JMP：跳到各自 blockStart(b)
        for ($b = 0; $b < $numBlocks; $b++) {
            $jmpIdx = $b * 5 + 4;
            $new[$jmpIdx][1] = $newBlockStart[$b] - ($jmpIdx + 1);
        }
        // 块内 JMP 回分发（idx 0）
        foreach ($dispatchJmps as $jmpIdx) {
            $new[$jmpIdx][1] = 0 - ($jmpIdx + 1);
        }
        return $new;
    }

    /**
     * 状态机混淆模块（独立层）。在基本块平坦化之外进一步做：
     *   1) 状态 ID 随机化：每个基本块的"状态值"由 salt 派生为不可预测的大整数（非 0..n 顺序），
     *      逆向者无法仅凭状态变量的取值反推基本块的执行顺序；
     *   2) 诱饵状态：插入若干"永不达"的虚假状态，其派发入口指向一段自转死块，
     *      撑大状态空间、干扰控制流图（CFG）重建。
     * 与 flattenSegment 共用基本块划分与偏移回填逻辑，但状态语义完全不同，是独立可切换的混淆层。
     * @param array<string,mixed> $program
     */
    private function stateMachineProgram(array &$program): void
    {
        // 含异常表的段不做状态机化：状态机同样重排/插入指令使绝对 pc 失真（见 flattenProgram 注释）。
        if (!$this->isGenSeg($program['main'] ?? []) && count($program['main'] ?? []) <= self::FLATTEN_CAP && empty($program['mainET'])) {
            $program['main'] = $this->stateMachineSegment($program['main'] ?? []);
        }
        // 同 flattenProgram：`?? []` 引用 foreach 写不回，必须先判存在再直接遍历
        if (!empty($program['funcs']) && is_array($program['funcs'])) {
            foreach ($program['funcs'] as $fn => &$seg) {
                if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['funcET'][$fn] ?? [])) {
                    $seg = $this->stateMachineSegment($seg);
                }
            }
            unset($seg);
        }
        if (!empty($program['classes']) && is_array($program['classes'])) {
            foreach ($program['classes'] as $cname => &$cls) {
                if (!empty($cls['methods']) && is_array($cls['methods'])) {
                    foreach ($cls['methods'] as $mn => &$seg) {
                        if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['classET'][$cname][$mn] ?? [])) {
                            $seg = $this->stateMachineSegment($seg);
                        }
                    }
                    unset($seg);
                }
            }
            unset($cls);
        }
        // include 嵌入段自包含，一并状态机化
        if (!empty($program['embeds']) && is_array($program['embeds'])) {
            foreach ($program['embeds'] as $eid => &$seg) {
                if (is_array($seg) && !$this->isGenSeg($seg) && count($seg) <= self::FLATTEN_CAP && empty($program['embedET'][$eid] ?? [])) {
                    $seg = $this->stateMachineSegment($seg);
                }
            }
            unset($seg);
        }
    }

    /**
     * 单段状态机混淆（随机状态 ID + 诱饵状态）。
     * @param array<int,array<int,mixed>> $code
     * @return array<int,array<int,mixed>>
     */
    private function stateMachineSegment(array $code): array
    {
        $n = count($code);
        if ($n === 0) {
            return $code;
        }
        $isBranch = static fn ($op): bool => $op === VmOp::JMP || $op === VmOp::JZ || $op === VmOp::JNZ || $op === VmOp::DISPATCH;
        $isTerm = static fn ($op): bool => $op === VmOp::RET || $op === VmOp::RET_VOID
            || $op === VmOp::HALT || $op === VmOp::EXIT_ || $op === VmOp::EXIT_VOID;

        // 段尾补 RET：避免循环退出 JZ 目标落段外导致死循环（同 flattenSegment）。
        if ($n > 0 && !$isTerm($code[$n - 1][0])) {
            $code[] = [VmOp::RET];
            $n = count($code);
        }

        // 1) 基本块起点（leaders）
        $leaders = [0];
        for ($i = 0; $i < $n; $i++) {
            $op = $code[$i][0];
            if ($isBranch($op)) {
                $leaders[] = $i + 1 + ($code[$i][1] ?? 0);
            }
            if ($isTerm($op) || $isBranch($op)) {
                $leaders[] = $i + 1;
            }
        }
        $leaders = array_values(array_unique($leaders));
        sort($leaders);
        $leaders = array_values(array_filter($leaders, static fn ($x): bool => $x >= 0 && $x < $n));

        // 2) 每条指令所属基本块 id
        $blockOf = [];
        $bid = -1;
        for ($i = 0; $i < $n; $i++) {
            if (in_array($i, $leaders, true)) {
                $bid++;
            }
            $blockOf[$i] = $bid;
        }
        $numBlocks = $bid + 1;
        if ($numBlocks <= 1) {
            return $code;
        }

        $blockStartOrig = [];
        foreach ($blockOf as $i => $b) {
            if (!isset($blockStartOrig[$b])) {
                $blockStartOrig[$b] = $i;
            }
        }

        // 3) 每个基本块的随机状态 ID（salted、唯一、非顺序）
        $blockState = [];
        $usedStates = [];
        for ($b = 0; $b < $numBlocks; $b++) {
            $st = $this->salt->deriveInt('sm-state-' . $b, 1, 1000000);
            while (isset($usedStates[$st])) {
                $st = ($st * 1103515245 + 12345) & 0x7FFFFFFF;
            }
            $usedStates[$st] = true;
            $blockState[$b] = $st;
        }

        // 诱饵状态 ID（永不达）
        $decoyCount = min(2 + $this->salt->deriveInt('sm-decoy-n', 0, 4), $numBlocks);
        $decoys = [];
        for ($d = 0; $d < $decoyCount; $d++) {
            $st = $this->salt->deriveInt('sm-decoy-' . $d, 1, 1000000);
            while (isset($usedStates[$st])) {
                $st = ($st * 1103515245 + 12345) & 0x7FFFFFFF;
            }
            $usedStates[$st] = true;
            $decoys[] = $st;
        }

        // 4) 生成新指令流
        $new = [];
        $dispatchJmps = [];
        // 派发序章：每个状态一条 DISPATCH（比对 + 相对跳转），不匹配则顺延到下一条。
        // 旧版每条 5 指令（PUSH_V / PUSH_C / EQ / JZ / JMP），而每次状态转移都要把这整条
        // 链从头跑一遍——一个 4 块的循环每轮就有 2 次转移 × 20 条指令，全靠压栈弹栈做比较。
        // 现每条 1 指令，链长降到 1/5，且不再碰操作数栈。
        for ($b = 0; $b < $numBlocks; $b++) {
            $new[] = [VmOp::DISPATCH, 0, self::ST_KEY, $blockState[$b]];   // 回填 -> newBlockStart[b]
        }
        foreach ($decoys as $dy) {
            $new[] = [VmOp::DISPATCH, 0, self::ST_KEY, $dy];               // 回填 -> decoyStart[d]
        }

        $newBlockStart = [];
        for ($b = 0; $b < $numBlocks; $b++) {
            $newBlockStart[$b] = count($new);
            $start = $blockStartOrig[$b];
            $end = ($b + 1 < $numBlocks) ? $blockStartOrig[$b + 1] : $n;
            for ($i = $start; $i < $end; $i++) {
                $ins = $code[$i];
                $op = $ins[0];
                if ($op === VmOp::JMP) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;
                    $new[] = [VmOp::SET_ST, self::ST_KEY, $blockState[$tb]];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } elseif ($op === VmOp::JZ) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;   // 条件为假
                    $fb = $blockOf[$i + 1] ?? 0;                     // 顺序落入（条件为真）
                    $new[] = [VmOp::JZ, 0];
                    $jzIdx = count($new) - 1;
                    $new[] = [VmOp::SET_ST, self::ST_KEY, $blockState[$fb]];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                    $tbLabel = count($new);
                    $new[$jzIdx][1] = $tbLabel - ($jzIdx + 1);
                    $new[] = [VmOp::SET_ST, self::ST_KEY, $blockState[$tb]];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } elseif ($op === VmOp::JNZ) {
                    $tb = $blockOf[$i + 1 + ($ins[1] ?? 0)] ?? 0;
                    $fb = $blockOf[$i + 1] ?? 0;
                    $new[] = [VmOp::JNZ, 0];
                    $jnzIdx = count($new) - 1;
                    $new[] = [VmOp::SET_ST, self::ST_KEY, $blockState[$fb]];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                    $trueLabel = count($new);
                    $new[$jnzIdx][1] = $trueLabel - ($jnzIdx + 1);
                    $new[] = [VmOp::SET_ST, self::ST_KEY, $blockState[$tb]];
                    $new[] = [VmOp::JMP, 0];
                    $dispatchJmps[] = count($new) - 1;
                } else {
                    $new[] = $ins;
                }
            }
        }

        // 诱饵块：自转回派发（永不达，纯干扰）
        $decoyStart = [];
        foreach ($decoys as $dy) {
            $decoyStart[] = count($new);
            $new[] = [VmOp::JMP, 0];
            $dispatchJmps[] = count($new) - 1;
        }

        // 5) 回填偏移（DISPATCH 一条占一个下标，故块 b 的派发项就是 $b 本身）
        for ($b = 0; $b < $numBlocks; $b++) {
            $jmpIdx = $b;
            $new[$jmpIdx][1] = $newBlockStart[$b] - ($jmpIdx + 1);
        }
        foreach ($decoys as $d => $dy) {
            $jmpIdx = $numBlocks + $d;
            $new[$jmpIdx][1] = $decoyStart[$d] - ($jmpIdx + 1);
        }
        foreach ($dispatchJmps as $jmpIdx) {
            $new[$jmpIdx][1] = 0 - ($jmpIdx + 1);
        }
        return $new;
    }

    // ============================================================
    //  二进制字节码容器（替代 json）：varint 指令边界 + 操作数类型标记
    // ============================================================

    private const TAG_NULL = 0;
    private const TAG_INT  = 1;
    private const TAG_STR  = 2;
    private const TAG_BOOL = 3;
    private const TAG_FLT  = 4;
    private const TAG_SEG  = 5;   // 内嵌段（属性默认值）

    private function bWriteVarint(string &$b, int $v): void
    {
        // 注意：不可对 $v 做 & 0x7FFFFFFF 截断——大整数幅值/计数/长度会越过 2^31，
        // 截断会静默损坏高位（乘积低 32 位偶然蒙混、高位全错）。调用点均为非负值。
        if ($v < 0) {
            // 防御性护栏：负值不应到达此处（调用方需先过 zigzag）。
            // 取低 63 位避免 >> 7 算术移位死循环，同时不影响任何正值路径。
            $v &= PHP_INT_MAX;
        }
        do {
            $c = $v & 0x7f;
            $v >>= 7;
            if ($v) {
                $c |= 0x80;
            }
            $b .= chr($c);
        } while ($v);
    }

    private function bReadVarint(string $b, int &$p): int
    {
        $v = 0;
        $s = 0;
        while (true) {
            $c = ord($b[$p++]);
            $v |= ($c & 0x7f) << $s;
            if (!($c & 0x80)) {
                break;
            }
            $s += 7;
        }
        return $v;
    }

    private function bWriteZig(string &$b, int $n): void
    {
        // 无符号 64 位 zigzag（n<<1）在有符号 64 位 PHP int 下会对 |n| >= 2^62 溢出，
        // 使 PHP_INT_MAX 编码成负值再经掩码后解码为 PHP_INT_MAX>>1。
        // 改为 1 字节子标记 + 非负 varint 幅值：0=非负值，1=负值（取正幅值，不含 MIN），2=PHP_INT_MIN。
        if ($n === PHP_INT_MIN) {
            $b .= chr(2);
        } elseif ($n < 0) {
            $b .= chr(1);
            $this->bWriteVarint($b, -$n);
        } else {
            $b .= chr(0);
            $this->bWriteVarint($b, $n);
        }
    }

    private function bReadZig(string $b, int &$p): int
    {
        $t = ord($b[$p++]);
        if ($t === 2) {
            return PHP_INT_MIN;
        }
        $m = $this->bReadVarint($b, $p);
        return $t === 1 ? -$m : $m;
    }

    /**
     * 写一个值。$enc=true 时字符串走【符号密文】（symEncode），与运行期
     * $___sval___ 的解密互为逆操作；常量池段（extractConstPool）传 false，
     * 因其自带独立加密（cpoolEncrypt），不可再叠一层。
     * @param mixed $v
     */
    private function bWriteVal(string &$b, $v, bool $enc = false): void
    {
        if ($v === null) {
            $b .= chr($this->tagOf(self::TAG_NULL));
        } elseif (is_bool($v)) {
            $b .= chr($this->tagOf(self::TAG_BOOL)) . chr($v ? 1 : 0);
        } elseif (is_int($v)) {
            $b .= chr($this->tagOf(self::TAG_INT));
            $this->bWriteZig($b, $v);
        } elseif (is_float($v)) {
            $b .= chr($this->tagOf(self::TAG_FLT)) . pack('d', $v);
        } elseif (is_string($v)) {
            $s = $enc ? $this->symEncode($v) : $v;
            $b .= chr($this->tagOf(self::TAG_STR));
            $this->bWriteVarint($b, strlen($s));
            $b .= $s;
        } else {
            $b .= chr($this->tagOf(self::TAG_NULL));
        }
    }

    /** @return mixed */
    private function bReadVal(string $b, int &$p)
    {
        // 容器格式随机化：读回的字节先经逆映射还原为【语义 TAG】（未知字节 → -1，
        // 落入 default 返回 null，与旧版「未知 tag 返回 null」的语义一致）。
        $t = $this->tagSem(ord($b[$p++]));
        switch ($t) {
            case self::TAG_NULL:
                return null;
            case self::TAG_BOOL:
                return ord($b[$p++]) === 1;
            case self::TAG_INT:
                return $this->bReadZig($b, $p);
            case self::TAG_FLT:
                $x = unpack('d', substr($b, $p, 8));
                $p += 8;
                return $x === false ? 0.0 : $x[1];
            case self::TAG_STR:
                $n = $this->bReadVarint($b, $p);
                $s = substr($b, $p, $n);
                $p += $n;
                return $s;
            default:
                return null;
        }
    }

    /** @param array<int,array<int,mixed>> $seg */
    private function bWriteSeg(string &$b, array $seg, bool $enc = false): void
    {
        $this->bWriteVarint($b, count($seg));
        foreach ($seg as $ins) {
            $this->bWriteVarint($b, (int) ($ins[0] ?? 0));
            $argc = count($ins) - 1;
            $this->bWriteVarint($b, $argc);
            for ($k = 1; $k <= $argc; $k++) {
                $this->bWriteVal($b, $ins[$k] ?? null, $enc);
            }
        }
    }

    /** @return array<int,array<int,mixed>> */
    private function bReadSeg(string $b, int &$p): array
    {
        $n = $this->bReadVarint($b, $p);
        $seg = [];
        for ($i = 0; $i < $n; $i++) {
            $op = $this->bReadVarint($b, $p);
            $argc = $this->bReadVarint($b, $p);
            $ins = [$op];
            for ($k = 0; $k < $argc; $k++) {
                $ins[] = $this->bReadVal($b, $p);
            }
            $seg[] = $ins;
        }
        return $seg;
    }

    /**
     * 将整个程序（main/funcs/classes，含已重映射的操作码与属性默认值段）序列化为二进制串。
     * 操作码与偏移用 varint（边界不可推算），操作数带类型标记。
     * @param array<string,mixed> $program
     */
    /**
     * VM 常量池加密（构建端）：把程序中所有 PUSH_C 的字面量操作数抽入独立常量池，
     * 指令操作数改写为池索引（整数），返回未加密的池二进制（count + 逐值 bWriteVal）。
     *
     * 覆盖范围：main / funcs / classes.props|methods|consts / embeds /
     * funcParams 与 classParams 的默认值段 —— 凡可能出现 PUSH_C 的段。
     * 重复字面量去重（serialize 为键），池即索引表。
     *
     * 前置条件：必须在 junk/flatten/stateMachine/ISA/remap 全部完成之后调用
     * （它们只读操作码与跳转偏移）。本函数不改变指令条数与顺序，平坦化分发
     * 序章里的 [PUSH_C 块号] 同样入池——handler 取池值，语义不变。
     *
     * @param array<string,mixed> $program
     */
    private function extractConstPool(array &$program): string
    {
        $pool = [];
        $index = [];
        $add = function (array &$ins) use (&$pool, &$index): void {
            if (($ins[0] ?? 0) !== VmOp::PUSH_C || count($ins) < 2) {
                return;
            }
            $v = $ins[1];
            $key = serialize($v);   // 区分 1 / 1.0 / true / '1'
            if (!isset($index[$key])) {
                $index[$key] = count($pool);
                $pool[] = $v;
            }
            $ins[1] = $index[$key];
        };
        $walk = function (array &$seg) use (&$add): void {
            foreach ($seg as &$ins) {
                if (is_array($ins)) {
                    $add($ins);
                }
            }
            unset($ins);
        };
        if (isset($program['main']) && is_array($program['main'])) {
            $walk($program['main']);
        }
        foreach (['funcs'] as $segKey) {
            if (!empty($program[$segKey]) && is_array($program[$segKey])) {
                foreach ($program[$segKey] as $n => $seg) {
                    if (is_array($seg)) {
                        $walk($program[$segKey][$n]);
                    }
                }
            }
        }
        if (!empty($program['classes']) && is_array($program['classes'])) {
            foreach ($program['classes'] as $cn => $cls) {
                foreach (['props', 'methods', 'consts'] as $k) {
                    if (empty($cls[$k]) || !is_array($cls[$k])) {
                        continue;
                    }
                    foreach ($cls[$k] as $n => $seg) {
                        if (is_array($seg)) {
                            $walk($program['classes'][$cn][$k][$n]);
                        }
                    }
                }
            }
        }
        if (!empty($program['embeds']) && is_array($program['embeds'])) {
            foreach ($program['embeds'] as $i => $seg) {
                if (is_array($seg)) {
                    $walk($program['embeds'][$i]);
                }
            }
        }
        // 参数默认值段：spec = [ [paramName, defaultSeg|null], ... ]
        foreach (['funcParams' => 1, 'classParams' => 2] as $pKey => $depth) {
            if (empty($program[$pKey]) || !is_array($program[$pKey])) {
                continue;
            }
            foreach ($program[$pKey] as $k1 => $lvl1) {
                if (!is_array($lvl1)) {
                    continue;
                }
                if ($depth === 1) {
                    foreach ($lvl1 as $pi => $p) {
                        if (is_array($p[1] ?? null)) {
                            $walk($program[$pKey][$k1][$pi][1]);
                        }
                    }
                } else {
                    foreach ($lvl1 as $k2 => $lvl2) {
                        if (!is_array($lvl2)) {
                            continue;
                        }
                        foreach ($lvl2 as $pi => $p) {
                            if (is_array($p[1] ?? null)) {
                                $walk($program[$pKey][$k1][$k2][$pi][1]);
                            }
                        }
                    }
                }
            }
        }
        $b = '';
        $this->bWriteVarint($b, count($pool));
        foreach ($pool as $v) {
            // 与程序容器同一套符号密文：运行期 $___val___ 解密还原（cpool 段整体
            // 另有计数器流加密，两层独立密钥）。cpool 关闭时字面量内联在指令流里，
            // 由 packProgram 的 bWriteSeg(..., true) 走同一条加密路径——两种模式对称。
            $this->bWriteVal($b, $v, true);
        }
        return $b;
    }

    /**
     * VM 常量池加密（构建端）：计数器模式 SHA-256 流加密池二进制。
     * 密钥由 salt 独立派生（'vm-cpool'）——与分片密钥（$___KEYS___）无派生关系，
     * 静态提取任一枚钥都无法还原另一层。返回 base64 后的密文 + 密钥。
     *
     * @return array{data:string,key:string}
     */
    private function cpoolEncrypt(string $blob): array
    {
        $key = $this->salt->derive('vm-cpool', 32);
        $ks = '';
        $i = 0;
        while (strlen($ks) < strlen($blob)) {
            $ks .= hash('sha256', $key . ':' . $i, true);
            $i++;
        }
        return [
            'data' => base64_encode(substr($blob ^ $ks, 0, strlen($blob))),
            'key'  => base64_encode($key),
        ];
    }

    /**
     * VM 常量池解密序章（运行端 PHP 代码）：解密 + 解析常量池到 $cpoolVar 数组。
     * 复用字节码容器的 $___rv___ / $___val___ 读取器（decodeHelpers 先于本段执行）。
     *
     * @param array{data:string,key:string} $poolEnc
     */
    private function cpoolDecodePhp(array $poolEnc, string $cpoolVar): string
    {
        $x = $this->genName('cpx');
        $d = $this->genName('cpd');
        return '$' . $x . '=function($d,$k){$s=\'\';$i=0;while(strlen($s)<strlen($d)){$s.=hash(\'sha256\',$k.\':\'.$i,true);$i++;}return substr($d^$s,0,strlen($d));};'
            . '$' . $d . '=$' . $x . '(base64_decode(\'' . $poolEnc['data'] . '\'),base64_decode(\'' . $poolEnc['key'] . '\'));'
            . '$' . $cpoolVar . '=[];$___CPP___=0;$___CPN___=$___rv___($' . $d . ',$___CPP___);'
            . 'for($___CPI___=0;$___CPI___<$___CPN___;$___CPI___++){$' . $cpoolVar . '[]=$___val___($' . $d . ',$___CPP___);}';
    }

    /**
     * 把 Program 序列化为二进制容器：varint 长度 + 操作数类型标记（TAG_*）。
     * 布局：main 段 → funcs → classes(props/methods/consts) → globals →
     * funcParams → classParams → embeds → srcBase → natTbl。
     * @param array<string,mixed> $program
     */
    private function packProgram(array $program): string
    {
        $b = '';
        // v1.1.8 符号密文化：本函数写入的**所有字符串**均以 symKey 加密落盘
        // （运行期由 $___sval___ 系列读取器整表还原，语义零影响）。唯一例外是
        // natTbl —— 它自带 builtinReplace 的名编码、且在 CALLFN 内按需单条解码
        // （不是整表还原），保持「程序内存里也不出现原生函数名」的既有语义不变。
        $this->bWriteSeg($b, $program['main'] ?? [], true);
        $funcs = $program['funcs'] ?? [];
        $this->bWriteVarint($b, count($funcs));
        foreach ($funcs as $name => $seg) {
            $this->bWriteVal($b, $name, true);
            $this->bWriteSeg($b, $seg, true);
        }
        $classes = $program['classes'] ?? [];
        $this->bWriteVarint($b, count($classes));
        foreach ($classes as $cname => $cls) {
            $this->bWriteVal($b, $cname, true);
            $props = $cls['props'] ?? [];
            $this->bWriteVarint($b, count($props));
            foreach ($props as $pn => $def) {
                $this->bWriteVal($b, $pn, true);
                if ($def === null) {
                    $b .= chr($this->tagOf(self::TAG_NULL));
                } else {
                    $b .= chr($this->tagOf(self::TAG_SEG));
                    $this->bWriteSeg($b, $def, true);
                }
            }
            $methods = $cls['methods'] ?? [];
            $this->bWriteVarint($b, count($methods));
            foreach ($methods as $mn => $seg) {
                $this->bWriteVal($b, $mn, true);
                $this->bWriteSeg($b, $seg, true);
            }
            // 类常量（值同为可执行小段，SPROP 时惰性求值）
            $consts = $cls['consts'] ?? [];
            $this->bWriteVarint($b, count($consts));
            foreach ($consts as $cn => $cseg) {
                $this->bWriteVal($b, $cn, true);
                if ($cseg === null) {
                    $b .= chr($this->tagOf(self::TAG_NULL));
                } else {
                    $b .= chr($this->tagOf(self::TAG_SEG));
                    $this->bWriteSeg($b, $cseg, true);
                }
            }
        }
        // global 声明清单（供运行期在顶层帧调用边界同步全局帧）
        $gl = $program['globals'] ?? [];
        $this->bWriteVarint($b, count($gl));
        foreach ($gl as $g) {
            $this->bWriteVal($b, (string) $g, true);
        }
        // 函数参数规格（默认值段，供运行期补齐缺失实参）
        $fp = $program['funcParams'] ?? [];
        $this->bWriteVarint($b, count($fp));
        foreach ($fp as $fname => $spec) {
            $this->bWriteVal($b, (string) $fname, true);
            $this->bWriteParamSpec($b, $spec, true);
        }
        // 类方法参数规格（默认值段）
        $cp = $program['classParams'] ?? [];
        $this->bWriteVarint($b, count($cp));
        foreach ($cp as $cname => $specs) {
            $this->bWriteVal($b, (string) $cname, true);
            $this->bWriteVarint($b, count($specs));
            foreach ($specs as $mn => $spec) {
                $this->bWriteVal($b, (string) $mn, true);
                $this->bWriteParamSpec($b, $spec, true);
            }
        }
        // 类层级：classParents（类名=>父类名）与 classImpl（类名=>接口名集合），
        // instanceof 运行期沿链遍历用（VM 类是 stdClass+META，无真实继承关系）。
        // 顺序必须与 bytecodeHelpersTemplate 的 $___UNPACK___ 严格一致。
        $cps = $program['classParents'] ?? [];
        $this->bWriteVarint($b, count($cps));
        foreach ($cps as $cname => $parent) {
            $this->bWriteVal($b, (string) $cname, true);
            $this->bWriteVal($b, (string) $parent, true);
        }
        $cis = $program['classImpl'] ?? [];
        $this->bWriteVarint($b, count($cis));
        foreach ($cis as $cname => $ifaces) {
            $this->bWriteVal($b, (string) $cname, true);
            $this->bWriteVarint($b, count($ifaces));
            foreach ($ifaces as $iname => $_) {
                $this->bWriteVal($b, (string) $iname, true);
            }
        }
        // include 嵌入段（被包含文件编译产物，INCLUDE_EMBED 时按 id 取用）
        $embeds = $program['embeds'] ?? [];
        $this->bWriteVarint($b, count($embeds));
        foreach ($embeds as $seg) {
            $this->bWriteSeg($b, $seg, true);
        }
        // 源文件基目录：运行期动态 include 的相对路径回退基准
        // （原生按"调用脚本所在目录"解析，单文件产物已无该目录，退而求其次保意图）
        $this->bWriteVal($b, (string) ($program['srcBase'] ?? ''), true);
        // 原生函数名表（CALL_NATIVE 间接调用用）：count + 各名字
        // P8 arch_builtin_replace：开时把函数名盐化 XOR + base64 编码后再写入二进制包，
        // 静态分析在解包数据里看不到 strlen/array_map 等明文（运行期 CALLFN 内解码还原）。
        $natTbl = $program['natTbl'] ?? [];
        $this->bWriteVarint($b, count($natTbl));
        foreach ($natTbl as $n => $idx) {
            // 不走符号密文：natTbl 在运行期由 CALLFN **单条**解码（builtinReplace 时用
            // natKey），必须保持「整表不解密」的既有语义，否则程序内存里会重新出现
            // 明文原生函数名，抵消 arch_builtin_replace 的意义。
            $this->bWriteVal($b, $this->builtinReplace ? $this->natNameEncode((string) $n) : (string) $n, false);
        }
        // 异常表（try/catch/finally 真编译）：与 packProgram 写入顺序严格对应。
        // mainET 扁平表 → funcET(名=>表) → classET(类=>方法=>表) → embedET(按序表)。
        $this->bWriteExTab($b, $program['mainET'] ?? [], true);
        $funcET = $program['funcET'] ?? [];
        $this->bWriteVarint($b, count($funcET));
        foreach ($funcET as $name => $entries) {
            $this->bWriteVal($b, (string) $name, true);
            $this->bWriteExTab($b, $entries, true);
        }
        $classET = $program['classET'] ?? [];
        $this->bWriteVarint($b, count($classET));
        foreach ($classET as $owner => $ms) {
            $this->bWriteVal($b, (string) $owner, true);
            $this->bWriteVarint($b, count($ms));
            foreach ($ms as $mn => $entries) {
                $this->bWriteVal($b, (string) $mn, true);
                $this->bWriteExTab($b, $entries, true);
            }
        }
        $embedET = $program['embedET'] ?? [];
        $this->bWriteVarint($b, count($embedET));
        foreach ($embedET as $entries) {
            $this->bWriteExTab($b, $entries, true);
        }
        // 静态方法表（FCC 创建期校验：C::m(...) 对非静态方法即抛 Error）：
        // 类名 => 静态方法名集合。追加在末尾——顺序必须与 bytecodeHelpersTemplate
        // 的 $___UNPACK___ 严格一致（旧包无此段，向后不兼容，随版本一并发布）。
        $cs = $program['classStatic'] ?? [];
        $this->bWriteVarint($b, count($cs));
        foreach ($cs as $cname => $ms) {
            $this->bWriteVal($b, (string) $cname, true);
            $this->bWriteVarint($b, count($ms));
            foreach ($ms as $mn => $_) {
                $this->bWriteVal($b, (string) $mn, true);
            }
        }
        return $b;
    }

    /**
     * P8 arch_builtin_replace：natTbl 名的编码（与运行期 $___NDEC___ 解码互为逆操作）。
     * base64( name XOR keystream(natKey) ) —— keystream 由盐派生，空盐下仍为确定性值
     * （目的在于"非常量明文"，非保密；真正的不可还原由分片加密层承担）。
     */
    private function natNameEncode(string $name): string
    {
        return base64_encode($this->xorKeystream($name, $this->natKey));
    }

    /**
     * v1.1.8 VM 符号密文：base64( 符号 XOR keystream(symKey) )。
     * 与 natNameEncode 同构但**密钥独立**（vm-symkey vs vm-natkey），
     * 也与分片密钥（vm-chunk-*）、常量池密钥（vm-cpool）互不派生。
     *
     * 覆盖对象：程序容器内的**全部字符串**——类名 / 方法名 / 函数名 / 变量名 /
     * 属性名 / 常量名 / 异常表 kind-type-varName / 指令操作数里的符号串。
     * 运行期由 $___sval___ 系列读取器在解包时整表还原，语义零影响。
     *
     * 效果：攻击者即便从产物里提取出分片密钥并解开字节码容器，`strings` 也读不到
     * 任何符号名——只剩一坨密文。关掉（--no-vm-symbols）则退化为旧行为。
     */
    private function symEncode(string $s): string
    {
        if ($s === '' || !$this->symbols) {
            return $s;
        }
        return base64_encode($this->xorKeystream($s, $this->symKey));
    }

    /**
     * v1.1.8 容器格式随机化：为 6 个语义类型标记分配【本次构建专属】的字节值。
     * 按源文件内容派生（与 symKey 同源但不共用标签），保证：
     *   - 同 salt + 同源码 → 同一映射（构建可复现）；
     *   - 不同文件 → 不同映射（通用解容器脚本无法跨文件套用）；
     *   - 映射为双射（打包 / 解包严格互逆，语义零影响）。
     */
    private function initTagMap(string $source): void
    {
        $semantics = [
            self::TAG_NULL, self::TAG_INT, self::TAG_STR,
            self::TAG_BOOL, self::TAG_FLT, self::TAG_SEG,
        ];
        $label = 'vm-tag:' . substr(sha1($source), 0, 16);
        $bytes = [];
        for ($i = 0; $i < 4096 && count($bytes) < count($semantics); $i++) {
            $b = $this->salt->deriveInt($label . ':' . $i, 0, 255);
            if (!in_array($b, $bytes, true)) {
                $bytes[] = $b;
            }
        }
        // 派生出重复值时的兜底：补齐尚未占用的字节，保证映射仍是双射
        for ($b = 0; $b < 256 && count($bytes) < count($semantics); $b++) {
            if (!in_array($b, $bytes, true)) {
                $bytes[] = $b;
            }
        }
        $this->tagMap = [];
        $this->tagUnmap = [];
        foreach ($semantics as $k => $sem) {
            $this->tagMap[$sem] = $bytes[$k];
            $this->tagUnmap[$bytes[$k]] = $sem;
        }
    }

    /** 语义 TAG => 实际写入容器的字节 */
    private function tagOf(int $semantic): int
    {
        return $this->tagMap[$semantic] ?? $semantic;
    }

    /** 实际字节 => 语义 TAG（未知字节返回 -1） */
    private function tagSem(int $byte): int
    {
        return $this->tagUnmap[$byte] ?? -1;
    }

    /**
     * 序列化一组参数规格：[ [参数名, 默认值段|null, 标志位], ... ]
     * 标志位 bit0 = 引用参数（&$x），bit1 = 可变参数（...$x）。
     * 读取端见 bytecodeHelpersTemplate 的 $___ps___，顺序必须严格一致。
     * @param array<int,array{0:string,1:array<int,array<int,mixed>>|null,2:int}> $spec
     */
    private function bWriteParamSpec(string &$b, array $spec, bool $enc = false): void
    {
        $this->bWriteVarint($b, count($spec));
        foreach ($spec as $p) {
            $this->bWriteVal($b, (string) $p[0], $enc);
            $this->bWriteVarint($b, (int) ($p[2] ?? 0));
            if ($p[1] === null) {
                $b .= chr($this->tagOf(self::TAG_NULL));
            } else {
                $b .= chr($this->tagOf(self::TAG_SEG));
                $this->bWriteSeg($b, $p[1], $enc);
            }
        }
    }

    /**
     * 序列化一段异常表（try/catch/finally 真编译）：条目结构固定为
     * [tryStart(int), end(int), handlerPc(int), kind(str), type(str), varName(str)]。
     * 与 $___xet___（bytecodeHelpersTemplate）严格对应。
     * @param array<int,array{0:int,1:int,2:int,3:string,4:string,5:string}> $entries
     */
    private function bWriteExTab(string &$b, array $entries, bool $enc = false): void
    {
        $this->bWriteVarint($b, count($entries));
        foreach ($entries as $e) {
            $this->bWriteVarint($b, (int) ($e[0] ?? 0));
            $this->bWriteVarint($b, (int) ($e[1] ?? 0));
            $this->bWriteVarint($b, (int) ($e[2] ?? 0));
            $this->bWriteVal($b, (string) ($e[3] ?? ''), $enc);
            $this->bWriteVal($b, (string) ($e[4] ?? ''), $enc);
            $this->bWriteVal($b, (string) ($e[5] ?? ''), $enc);
        }
    }

    /**
     * 分片 + 独立加密：把二进制串切成 $n 片，每片用密钥流 XOR。
     *
     * $chain=false（默认）：每片密钥由 salt 独立派生（'vm-chunk-i'），与旧行为一致。
     * $chain=true（P8 arch_key_chain）：密钥构成哈希链——k0 = salt 派生的 master seed，
     *   k[i] = sha256(k[i-1] ‖ i)。返回的 keys 只含 seed 一个元素；运行期必须从 seed 起
     *   逐片顺序派生，静态提取单点密钥无法还原其它分片（前向链 + 盐种子）。
     * @return array{chunks:string[],keys:string[]}
     */
    private function encryptChunks(string $blob, int $n, bool $chain = false): array
    {
        $n = max(1, $n);
        $len = strlen($blob);
        $size = max(1, (int) ceil($len / $n));
        $chunks = [];
        $keys = [];
        $pos = 0;
        $i = 0;
        $prev = $chain ? $this->salt->derive('vm-keymaster', 32) : '';
        while ($pos < $len) {
            $part = substr($blob, $pos, $size);
            if ($chain) {
                $key = $prev;                 // 本片用当前链值
                if ($i === 0) {
                    $keys[] = $prev;          // 仅存 master seed
                }
            } else {
                $key = $this->salt->derive('vm-chunk-' . $i, 32);
                $keys[] = $key;
            }
            $chunks[] = $this->xorKeystream($part, $key);
            if ($chain) {
                // 推进到下一片密钥：sha256(当前链值 ‖ 片序)
                $prev = hash('sha256', $prev . ':' . $i, true);
            }
            $pos += $size;
            $i++;
        }
        // 兜底：空 blob（理论上不会）也保证 keys[0] 存在，供链式解码读取 seed
        if ($chain && $keys === []) {
            $keys[] = $this->salt->derive('vm-keymaster', 32);
        }
        return ['chunks' => $chunks, 'keys' => $keys];
    }

    private function xorKeystream(string $data, string $key): string
    {
        $n = strlen($data);
        $m = strlen($key);
        if ($m === 0) {
            return $data;
        }
        $r = '';
        for ($j = 0; $j < $n; $j++) {
            $r .= chr(ord($data[$j]) ^ ord($key[$j % $m]));
        }
        return $r;
    }

    /**
     * 字节码解码辅助（nowdoc）：在生成文件中定义 $___XOR___ 与 $___UNPACK___ 两个闭包。
     * 与上方 bRead* 系列一一对应，保证往返一致。
     */
    private function bytecodeHelpersTemplate(): string
    {
        return <<<'TPL'
$___XOR___=function(string $d,string $k):string{if(($m=strlen($k))===0){return $d;}$r='';for($j=0,$n=strlen($d);$j<$n;$j++){$r.=chr(ord($d[$j])^ord($k[$j%$m]));}return $r;};
// 二进制容器读取器提升到顶层作用域：$___UNPACK___ 与 VM 常量池解密序章
// （cpoolDecodePhp）共用，避免各自闭包内重复定义/顶层不可见。
$___rv___=function(string $bb,int &$p){$v=0;$s=0;while(true){$c=ord($bb[$p++]);$v|=($c&0x7f)<<$s;if(!($c&0x80)){break;}$s+=7;}return $v;};
$___rz___=function(string $bb,int &$p)use($___rv___){$t=ord($bb[$p++]);if($t===2){return PHP_INT_MIN;}$m=$___rv___($bb,$p);return $t===1?-$m:$m;};
// v1.1.8 VM 符号密文：$___SYMK___ 为盐派生密钥（构建期注入）。程序容器内写入的
// 字符串（类名/方法名/函数名/变量名/属性名/常量名/异常表三字段/指令操作数符号串）
// 全部以它加密落盘；本读取器负责解密还原，语义与旧版逐字节等价。
// $___rval___ 是**不解密**的原版读取器：仅供 natTbl 使用（natTbl 自带
// builtinReplace 的名编码、在 CALLFN 内单条解码，不能整表还原，否则程序内存里
// 会重新出现明文原生函数名，抵消 arch_builtin_replace 的意义）。
$___SYMK___=base64_decode('AWA_SYMKEY_PLACEHOLDER');
// v1.1.8 容器格式随机化：$___TM___ 是「实际字节 => 语义 TAG」的映射表（构建期注入，
// 逐构建不同）。读取器一律先查表再判断类型；未知字节按旧版行为退化为 STR
// （与 v1.1.7 的 default 分支语义一致），保证语义零影响。
$___TM___=AWA_TAGMAP_PLACEHOLDER;
$___rval___=function(string $bb,int &$p)use($___rv___,$___rz___,$___TM___){$t=$___TM___[ord($bb[$p++])]??2;if($t===0){return null;}if($t===3){return ord($bb[$p++])===1;}if($t===1){return $___rz___($bb,$p);}if($t===4){$x=unpack('d',substr($bb,$p,8));$p+=8;return ($x===false)?0.0:$x[1];}$n=$___rv___($bb,$p);$s=substr($bb,$p,$n);$p+=$n;return $s;};
$___val___=function(string $bb,int &$p)use($___rv___,$___rz___,$___SYMK___,$___TM___){$t=$___TM___[ord($bb[$p++])]??2;if($t===0){return null;}if($t===3){return ord($bb[$p++])===1;}if($t===1){return $___rz___($bb,$p);}if($t===4){$x=unpack('d',substr($bb,$p,8));$p+=8;return ($x===false)?0.0:$x[1];}$n=$___rv___($bb,$p);$s=substr($bb,$p,$n);$p+=$n;$m=strlen($___SYMK___);if($m===0){return $s;}$d=base64_decode($s);if($d===false||$d===''){return $s;}$r='';for($j=0,$l=strlen($d);$j<$l;$j++){$r.=chr(ord($d[$j])^ord($___SYMK___[$j%$m]));}return $r;};
$___seg___=function(string $bb,int &$p)use($___rv___,$___val___){$n=$___rv___($bb,$p);$seg=[];for($i=0;$i<$n;$i++){$op=$___rv___($bb,$p);$argc=$___rv___($bb,$p);$ins=[$op];for($k=0;$k<$argc;$k++){$ins[]=$___val___($bb,$p);}$seg[]=$ins;}return $seg;};
$___ps___=function(string $bb,int &$p)use($___rv___,$___val___,$___seg___,$___TM___){$n=$___rv___($bb,$p);$spec=[];for($i=0;$i<$n;$i++){$pn=$___val___($bb,$p);$fl=$___rv___($bb,$p);$tt=$___TM___[ord($bb[$p++])]??5;$spec[]=[$pn,($tt===0?null:$___seg___($bb,$p)),$fl];}return $spec;};
$___xet___=function(string $bb,int &$p)use($___rv___,$___val___){$n=$___rv___($bb,$p);$tab=[];for($i=0;$i<$n;$i++){$a=$___rv___($bb,$p);$b2=$___rv___($bb,$p);$c=$___rv___($bb,$p);$k=$___val___($bb,$p);$t=$___val___($bb,$p);$v=$___val___($bb,$p);$tab[]=[$a,$b2,$c,$k,$t,$v];}return $tab;};
$___UNPACK___=function(string $b)use($___rv___,$___val___,$___rval___,$___seg___,$___ps___,$___xet___,$___TM___){
$p=0;$main=$___seg___($b,$p);$nF=$___rv___($b,$p);$funcs=[];for($i=0;$i<$nF;$i++){$name=$___val___($b,$p);$funcs[$name]=$___seg___($b,$p);}$nC=$___rv___($b,$p);$classes=[];for($i=0;$i<$nC;$i++){$cname=$___val___($b,$p);$nP=$___rv___($b,$p);$props=[];for($j=0;$j<$nP;$j++){$pn=$___val___($b,$p);$tt=$___TM___[ord($b[$p++])]??5;if($tt===0){$props[$pn]=null;}else{$props[$pn]=$___seg___($b,$p);}}$nM=$___rv___($b,$p);$methods=[];for($j=0;$j<$nM;$j++){$mn=$___val___($b,$p);$methods[$mn]=$___seg___($b,$p);}$nK=$___rv___($b,$p);$consts=[];for($j=0;$j<$nK;$j++){$cn=$___val___($b,$p);$tt=$___TM___[ord($b[$p++])]??5;if($tt===0){$consts[$cn]=null;}else{$consts[$cn]=$___seg___($b,$p);}}$classes[$cname]=['props'=>$props,'methods'=>$methods,'consts'=>$consts];}$nG=$___rv___($b,$p);$globals=[];for($i=0;$i<$nG;$i++){$globals[]=$___val___($b,$p);}$nFP=$___rv___($b,$p);$funcParams=[];for($i=0;$i<$nFP;$i++){$name=$___val___($b,$p);$funcParams[$name]=$___ps___($b,$p);}$nCP=$___rv___($b,$p);$classParams=[];for($i=0;$i<$nCP;$i++){$cname=$___val___($b,$p);$nM=$___rv___($b,$p);$sp=[];for($j=0;$j<$nM;$j++){$mn=$___val___($b,$p);$sp[$mn]=$___ps___($b,$p);}$classParams[$cname]=$sp;}$nCPS=$___rv___($b,$p);$classParents=[];for($i=0;$i<$nCPS;$i++){$cname=$___val___($b,$p);$classParents[$cname]=$___val___($b,$p);}$nCIS=$___rv___($b,$p);$classImpl=[];for($i=0;$i<$nCIS;$i++){$cname=$___val___($b,$p);$nI=$___rv___($b,$p);$ifs=[];for($j=0;$j<$nI;$j++){$ifs[$___val___($b,$p)]=true;}$classImpl[$cname]=$ifs;}$nE=$___rv___($b,$p);$embeds=[];for($i=0;$i<$nE;$i++){$embeds[]=$___seg___($b,$p);}$srcBase=$___val___($b,$p);$nN=$___rv___($b,$p);$natTbl=[];for($i=0;$i<$nN;$i++){$natTbl[]=$___rval___($b,$p);}$mainET=$___xet___($b,$p);$nFE=$___rv___($b,$p);$funcET=[];for($i=0;$i<$nFE;$i++){$fn=$___val___($b,$p);$funcET[$fn]=$___xet___($b,$p);}$nCE=$___rv___($b,$p);$classET=[];for($i=0;$i<$nCE;$i++){$co=$___val___($b,$p);$nM=$___rv___($b,$p);$ms=[];for($j=0;$j<$nM;$j++){$mn=$___val___($b,$p);$ms[$mn]=$___xet___($b,$p);}$classET[$co]=$ms;}$nEE=$___rv___($b,$p);$embedET=[];for($i=0;$i<$nEE;$i++){$embedET[]=$___xet___($b,$p);}$nCS=$___rv___($b,$p);$classStatic=[];for($i=0;$i<$nCS;$i++){$cname=$___val___($b,$p);$nM=$___rv___($b,$p);$sm=[];for($j=0;$j<$nM;$j++){$sm[$___val___($b,$p)]=true;}$classStatic[$cname]=$sm;}return ['main'=>$main,'funcs'=>$funcs,'classes'=>$classes,'globals'=>$globals,'funcParams'=>$funcParams,'classParams'=>$classParams,'classParents'=>$classParents,'classImpl'=>$classImpl,'embeds'=>$embeds,'srcBase'=>$srcBase,'natTbl'=>$natTbl,'mainET'=>$mainET,'funcET'=>$funcET,'classET'=>$classET,'embedET'=>$embedET,'classStatic'=>$classStatic];};
TPL;
    }
}
