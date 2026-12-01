<?php
/**
 * 配置解析 / 校验
 *
 * 统一归一化：命令行参数、JSON 配置文件、数组，三者最终都收敛为同一个配置数组。
 * 提供默认值（来自 config.default.php）与基础校验。
 */

declare(strict_types=1);

final class Config
{
    /** @var array<string,mixed> */
    private array $data;

    /**
     * @param array<string,mixed> $overrides 来自 CLI / JSON 的覆盖项
     */
    public function __construct(array $overrides = [])
    {
        $defaults = require __DIR__ . '/../config.default.php';
        $this->data = array_merge($defaults, $overrides);
        $this->normalize();
    }

    private function normalize(): void
    {
        $b = fn ($v) => is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $i = fn ($v) => is_numeric($v) ? (int) $v : 0;

        $this->data['repeat']        = max(1, $i($this->data['repeat']));
        $this->data['var_length']    = max(4, $i($this->data['var_length']));
        if (!empty($this->data['var_enc_length'])) {
            $this->data['var_length'] = max(4, $i($this->data['var_enc_length']));
        }
        $this->data['func_length']   = max(4, $i($this->data['func_length']));
        $this->data['var_split']     = max(1, $i($this->data['var_split']));
        // 保留属性名（框架应用必需：属性名跨文件/跨框架按原文访问，重命名会脱节）
        $this->data['var_keep_props'] = $b($this->data['var_keep_props'] ?? false) ?? false;
        // 保留参数名（框架应用必需：路由绑定 / 依赖注入 / 命名参数按参数名匹配）
        $this->data['var_keep_params'] = $b($this->data['var_keep_params'] ?? false) ?? false;
        $this->data['str_length']    = max(0, $i($this->data['str_length']));
        // v1.3.2 最外层变量内容编码（默认开）：把全局作用域赋值语句里的字符串
        // 字面量拆成"常量拼接"（'pro'.'duction'）。纯编译期折叠，运行期零指令，
        // 是最廉价的一层——没有函数调用、没有解码器、不改运行特征。
        $this->data['var_pack']          = $b($this->data['var_pack'] ?? true) ?? true;
        $this->data['var_pack_segments'] = max(2, min(6, $i($this->data['var_pack_segments'] ?? 3)));
        $this->data['var_pack_min']      = max(0, min(64, $i($this->data['var_pack_min'] ?? 3)));

        $this->data['func_call']     = $b($this->data['func_call']) ?? false;
        $this->data['func_call_enc'] = $b($this->data['func_call_enc']) ?? false;
        $this->data['class_obf']     = $b($this->data['class_obf']) ?? false;
        $this->data['html']          = $b($this->data['html']) ?? false;
        $this->data['num_enc']       = $b($this->data['num_enc']) ?? false;
        $this->data['gz']            = $b($this->data['gz']) ?? false;
        $this->data['insert_dead']   = $b($this->data['insert_dead']) ?? false;
        $this->data['no_comments']   = $b($this->data['no_comments']) ?? false;
        $this->data['strip_newline'] = $b($this->data['strip_newline']) ?? false;
        $this->data['compress']      = $b($this->data['compress']) ?? false;

        // Token 形态混淆（大小写/字面量/引号/heredoc/诱饵注释）
        // 注意：config.default.php 不含 token_* 键（散装 CLI 模式按需覆盖），
        // 读取一律带 ?? 默认，避免 PHP 8 的 undefined array key 警告。
        $this->data['token_obf']     = $b($this->data['token_obf'] ?? false) ?? false;
        $this->data['token_case']    = $b($this->data['token_case'] ?? true) ?? true;
        $this->data['token_literal'] = $b($this->data['token_literal'] ?? true) ?? true;
        $this->data['token_quote']   = $b($this->data['token_quote'] ?? true) ?? true;
        $this->data['token_heredoc'] = $b($this->data['token_heredoc'] ?? false) ?? false;
        $this->data['token_decoy']   = max(0, min(50, $i($this->data['token_decoy'] ?? 3)));
        // 语义等价变换层
        $this->data['semantic']          = $b($this->data['semantic'] ?? false) ?? false;
        $this->data['semantic_strength'] = max(1, min(3, $i($this->data['semantic_strength'] ?? 2)));
        // 否定旗标折叠：CLI 的 --token-no-case / --token-no-literal / --token-no-quote
        // 被解析为 token_no_* 键，统一折算到对应正开关上（分层模式不经此路径）
        foreach (['case', 'literal', 'quote'] as $flag) {
            if (!empty($this->data['token_no_' . $flag])) {
                $this->data['token_' . $flag] = false;
            }
        }

        // 第三阶段开关
        $this->data['vm']            = $b($this->data['vm']) ?? false;
        // VM JIT 友好模式（默认开）：解释器以内联栈形式发射，可被 OPcache 追踪 JIT 编译；
        // 关时回退旧闭包栈（最大兼容，性能略低）。
        $this->data['vm_jit']        = $b($this->data['vm_jit'] ?? true) ?? true;
        $this->data['vm_inloop']     = $b($this->data['vm_inloop'] ?? true) ?? true;
        $this->data['vm_selfcheck']  = $b($this->data['vm_selfcheck'] ?? true) ?? true;
        // VM 常量池加密（默认开）：PUSH_C 字面量抽入独立加密常量池；--no-vm-cpool 关
        $this->data['vm_cpool']      = $b($this->data['vm_cpool'] ?? true) ?? true;
        // v1.2.8：VM 解释器本体 Logic 恒等式混淆（默认开）；--no-vm-runtime-logic 关
        $this->data['vm_runtime_logic'] = $b($this->data['vm_runtime_logic'] ?? true) ?? true;
        // VM 符号密文化（默认开）：程序容器内的类名/方法名/函数名/变量名/属性名/常量名
        // 全部以盐派生密钥加密落盘，运行期解包时还原；--no-vm-symbols 关
        $this->data['vm_symbols']    = $b($this->data['vm_symbols'] ?? true) ?? true;
        $this->data['eval']          = $b($this->data['eval']) ?? false;
        $this->data['anti_debug']    = $b($this->data['anti_debug']) ?? false;
        $this->data['anti_hook']     = $b($this->data['anti_hook']) ?? false;
        $this->data['anti_tamper']   = $b($this->data['anti_tamper']) ?? false;
        $this->data['str_xor']       = $b($this->data['str_xor']) ?? false;
        $this->data['no_banner']     = $b($this->data['no_banner']) ?? false;
        $this->data['goto']          = max(0, $i($this->data['goto']));
        $this->data['goto_cpx']      = max(0, $i($this->data['goto_cpx']));
        // GOTO 诱饵死状态数：每个分派器注入 N 个不可达 case（调试器强跳即自锁），默认 2
        $this->data['goto_trap']     = max(0, min(4, $i($this->data['goto_trap'] ?? 2)));
        // 原生状态机层（从 VM 字节码层拆出的通用控制流混淆，默认中强度）
        $this->data['sm_complexity'] = max(2, min(32, $i($this->data['sm_complexity'] ?? 8)));
        $this->data['sm_passes']     = max(1, min(5, $i($this->data['sm_passes'] ?? 2)));
        $this->data['sm_traps']      = max(0, min(4, $i($this->data['sm_traps'] ?? 2)));
        $this->data['sm_opaque']     = $b($this->data['sm_opaque'] ?? true) ?? true;
        $this->data['eval_layers']   = max(1, $i($this->data['eval_layers']));
        $this->data['junk_funcs']    = max(0, $i($this->data['junk_funcs']));
        $this->data['cfg']           = in_array($this->data['cfg'], ['low', 'medium', 'high'], true) ? $this->data['cfg'] : '';
        $this->data['php_version']   = in_array($this->data['php_version'], ['7.4', '8.0', '8.1', '8.2', '8.3'], true)
            ? $this->data['php_version'] : '8.1';
        $this->data['opcache']        = $b($this->data['opcache'] ?? false) ?? false;
        // v1.2.7：工程模式并行构建的 worker 数（1=串行；>1 时用 pcntl fork 分发文件）
        $this->data['jobs']           = max(1, min(256, $i($this->data['jobs'] ?? 1)));
        // v1.2.8：构建期纯计算循环折叠（默认开）；激进恒等式压缩/剪枝层（默认关）
        $this->data['loop_fold']            = $b($this->data['loop_fold'] ?? true) ?? true;

        // 分层 / VM 层相关字段
        $this->data['vm_flatten']     = $b($this->data['vm_flatten'] ?? false) ?? false;
        $this->data['vm_state_machine'] = $b($this->data['vm_state_machine'] ?? false) ?? false;
        $this->data['vm_chunks']      = max(1, $i($this->data['vm_chunks'] ?? 3));
        $this->data['vm_linker']      = (string) ($this->data['vm_linker'] ?? '');
        $this->data['vm_link_modules'] = $b($this->data['vm_link_modules'] ?? true) ?? true;
        $this->data['vm_junk']         = max(0, $i($this->data['vm_junk'] ?? 0));
        // P8 架构方向（默认全关，不回退既有行为）；--vm-p8 为总开关（聚合预设，单项可覆盖）
        $p8 = $b($this->data['vm_p8'] ?? false) ?? false;
        $this->data['vm_keychain']      = $b($this->data['vm_keychain'] ?? $p8) ?? false;
        $this->data['vm_builtin_replace'] = $b($this->data['vm_builtin_replace'] ?? $p8) ?? false;
        $this->data['vm_morph']         = $b($this->data['vm_morph'] ?? $p8) ?? false;
        $this->data['vm_fake_fog']      = max(0, min(200, $i($this->data['vm_fake_fog'] ?? ($p8 ? 6 : 0))));
        $this->data['vm_probe']         = max(0, min(50, $i($this->data['vm_probe'] ?? ($p8 ? 4 : 0))));
        // VM 嵌套层数（真·嵌套 VM）：>=2 时把上一层 VM 产物再喂给 VM 编译。默认 1（单层）。
        $this->data['vm_layers']        = max(1, $i($this->data['vm_layers'] ?? 1));
        // VM opcode 组合执行（--vm-combo）：把单 opcode 拆成等价多指令序列，打破 1:1 映射，
        // 抗反编译。0=关；>0 为强度 1~3（越高等价指令序列越密）。CLI 仅给 --vm-combo 时默认 2。
        $combo = $this->data['vm_combo'] ?? 0;
        $combo = ($combo === true) ? 2 : (int) $combo;
        $this->data['vm_combo']         = max(0, min(3, $combo));
        // 指令集加速条数：裸 --vm-super-isa（无值）按默认 3 处理，避免被当成 1
        $sisa = $this->data['vm_super_isa'] ?? 3;
        $sisa = ($sisa === true || $sisa === '' || $sisa === null) ? 3 : (int) $sisa;
        $this->data['vm_super_isa']     = max(0, min(24, $sisa));
        // VM 字节码拆解（--vm-isa-split）：同一语义 opcode 的等价 ISA 形态数（1=关，2=双形态，
        // 3=三形态，4=四形态；默认 2）。裸开关按 2 处理。
        $isaSplit = $this->data['vm_isa_split'] ?? 2;
        $isaSplit = ($isaSplit === true || $isaSplit === '' || $isaSplit === null) ? 2 : (int) $isaSplit;
        $this->data['vm_isa_split']     = max(1, min(4, $isaSplit));
        $this->data['junk_runtime']   = $b($this->data['junk_runtime'] ?? false) ?? false;
        $this->data['junk_intensity'] = max(1, min(10, $i($this->data['junk_intensity'] ?? 1)));
        $this->data['junk_fake_b64']  = $b($this->data['junk_fake_b64'] ?? true) ?? true;
        $this->data['junk_fake_echo'] = $b($this->data['junk_fake_echo'] ?? true) ?? true;
        $this->data['junk_tangle']    = $b($this->data['junk_tangle'] ?? false) ?? false;
        $this->data['dead_density']   = max(1, min(10, $i($this->data['dead_density'] ?? 3)));
        $this->data['ad_probes']      = (string) ($this->data['ad_probes'] ?? '');
        $this->data['ad_intensity']   = max(1, min(4, $i($this->data['ad_intensity'] ?? 2)));
        $this->data['ah_strict']      = $b($this->data['ah_strict'] ?? true) ?? true;
        $this->data['at_segments']    = max(2, min(8, $i($this->data['at_segments'] ?? 4)));
        $this->data['at_shutdown']    = $b($this->data['at_shutdown'] ?? true) ?? true;
        $this->data['gz_decoy']       = $b($this->data['gz_decoy'] ?? true) ?? true;
        $this->data['gz_chunks']      = max(1, min(6, $i($this->data['gz_chunks'] ?? 3)));
        // 结构指纹毒化壳：文件指纹参与解密密钥派生（美化/篡改 → 解出乱码，无分支可绕）
        $this->data['struct_poison']  = $b($this->data['struct_poison'] ?? false) ?? false;
        // 换行缠绕壳：注入大量换行符，数量 = ceil(输入源码字节数 / divisor)，默认 1/5；
        // 全部插进代码内部、并按每一层壳平均分摊；未落地余量兜底到文件头部。
        // 配合结构指纹毒化壳（删空白/去空行 → 密文与指纹错位）。默认关。
        $this->data['newline_poison']         = $b($this->data['newline_poison'] ?? false) ?? false;
        $this->data['newline_poison_divisor'] = max(2, min(64, (int) ($this->data['newline_poison_divisor'] ?? 2)));
        $this->data['newline_poison_min']     = max(0, (int) ($this->data['newline_poison_min'] ?? 0));
        // 旧参数（按行数比例），1.0.9 起不再参与计算，仅保留以兼容老配置文件
        $this->data['newline_poison_ratio']   = max(0.0, min(1.0, (float) ($this->data['newline_poison_ratio'] ?? 0.1)));
        // 蜜罐函数：拟真高价值命名的钓鱼假函数，被调用即拖慢调试并返回诱饵密钥
        $this->data['honeypot']       = max(0, $i($this->data['honeypot'] ?? 0));
        // 逐层壳自保护：每层壳解码逻辑再被外层混淆护住；强度 1-3 控制语义变换激进度
        $this->data['shell_shield']          = $b($this->data['shell_shield'] ?? true) ?? true;
        $this->data['shell_shield_intensity'] = max(1, min(3, $i($this->data['shell_shield_intensity'] ?? 2)));
        // 逐层内联：每个 shell 壳包裹后都对新增的解码逻辑做一次模块链接（每层独立
        // 前缀避免函数重定义）。默认关，--inline-each-layer 开启；高强度预设默认开。
        $this->data['inline_each_layer']     = $b($this->data['inline_each_layer'] ?? false) ?? false;
        // Confrontation-LLM：反 LLM 静态分析（误导性注释 + 生僻 CJK 散布）。默认关。
        // 互斥注释：成对投放互相矛盾的注释（死在 vs 活路径/归属/版本/修复状态/覆盖率…），
        // 落在每层壳的内部（密文载荷里），迫使静态分析逐条验证、显著抬高成本。默认开。
        $this->data['mutual_comments']          = $b($this->data['mutual_comments'] ?? true) ?? true;
        $this->data['mutual_intensity']         = max(1, min(3, $i($this->data['mutual_intensity'] ?? 2)));
        $this->data['confrontation_llm']        = $b($this->data['confrontation_llm'] ?? false) ?? false;
        $this->data['confrontation_intensity']  = max(1, min(3, $i($this->data['confrontation_intensity'] ?? 2)));
        // 深度反AST：把语句位 echo/print/return 的常量字面量改写成"累加器 + 恒等表达式"形式
        $this->data['anti_ast'] = $b($this->data['anti_ast'] ?? false) ?? false;
        // 超激进逻辑变换（反 AST 超集）：任意位置表达式恒等重组 + 临时变量缠结
        $this->data['logic']           = $b($this->data['logic'] ?? false) ?? false;
        $this->data['logic_intensity'] = max(1, min(3, $i($this->data['logic_intensity'] ?? 2)));
        // v1.2.4 逐壳层激进变换 + 天马行空加强档
        $this->data['logic_shell']           = $b($this->data['logic_shell'] ?? false) ?? false;
        $this->data['logic_shell_intensity'] = max(1, min(3, $i($this->data['logic_shell_intensity'] ?? 2)));
        $this->data['logic_shell_maxlen']    = max(0, $i($this->data['logic_shell_maxlen'] ?? 512));
        $this->data['logic_wild']            = $b($this->data['logic_wild'] ?? false) ?? false;
        // v1.3.0：低成本恒等积木（十进制分块 + 位运算），默认开
        $this->data['logic_cheap']           = $b($this->data['logic_cheap'] ?? true) ?? true;
        // 循环内轻量注入（logic 层性能项）：静态可估迭代数 > 阈值的大循环里，字面量
        // 只注入「运算符 + 字面量」级恒等（编译期常量折叠，运行期零指令），不再使用
        // strlen(sha1(…)) / base64_decode(…) 这类函数调用积木——那会被迭代数放大成 N 倍。
        // 旧键 logic_loop_hoist 作为别名继续接受，显式 false 同样关闭。
        $light = $this->data['logic_loop_light'] ?? $this->data['logic_loop_hoist'] ?? true;
        $this->data['logic_loop_light']     = $b($light) ?? true;
        $this->data['logic_loop_hoist']     = $this->data['logic_loop_light'];
        $this->data['logic_loop_threshold'] = max(0, min(1000000, $i($this->data['logic_loop_threshold'] ?? 20)));
        // v1.2.7：混写模板（PHP/HTML 交错）默认跳过 logic / decoy 激进变换层以保证运行期
        // 逐字节一致；显式设为 false 可强制开启（不推荐，边界场景会改炸输出）。
        $this->data['mixed_html_skip_aggressive'] = $b($this->data['mixed_html_skip_aggressive'] ?? true) ?? true;
        // v1.2.5 编译时优化（常量预计算）+ 函数型代码打散。
        // 散装键路径由 pipelineOnce 直接消费；分层路径由 constfold / funcsplit 层
        // 通过 layerConfig() 注入同名键，二者共用同一组归一化。
        $this->data['const_fold']       = $b($this->data['const_fold'] ?? false) ?? false;
        $this->data['const_fold_level'] = max(1, min(3, $i($this->data['const_fold_level'] ?? 2)));
        $this->data['func_split']       = $b($this->data['func_split'] ?? true) ?? true;
        $this->data['func_split_level'] = max(1, min(3, $i($this->data['func_split_level'] ?? 1)));
        $this->data['func_split_max']   = max(0, $i($this->data['func_split_max'] ?? 64));
        // v1.2.6 多变恒真三分支诱饵
        $this->data['decoy']            = $b($this->data['decoy'] ?? true) ?? true;
        $this->data['decoy_level']      = max(1, min(3, $i($this->data['decoy_level'] ?? 2)));
        // v1.3.0 运行时环境门闩（PHP 版本 / 时间 / 反调试布尔 / 是否被 include）
        // 默认开启：四个探针都是 O(1) 的廉价运算，文件级只取一次。
        $this->data['envgate']          = $b($this->data['envgate'] ?? true) ?? true;
        $this->data['envgate_max']      = max(0, min(512, $i($this->data['envgate_max'] ?? 8)));
        $this->data['envgate_version']  = $b($this->data['envgate_version'] ?? true) ?? true;
        $this->data['envgate_time']     = $b($this->data['envgate_time'] ?? true) ?? true;
        $this->data['envgate_debug']    = $b($this->data['envgate_debug'] ?? true) ?? true;
        $this->data['envgate_include']  = $b($this->data['envgate_include'] ?? true) ?? true;
        // v1.3.0 状态机：case 标签改用运行期变量基址 + 偏移，静态列不出分支表
        $this->data['sm_dynamic_case']  = $b($this->data['sm_dynamic_case'] ?? true) ?? true;

        // 白名单：不混淆的目录 / 文件 / 符号（目录模式可整文件跳过；符号保留原名）
        $wlKeys = ['dirs', 'files', 'variables', 'functions', 'classes', 'constants', 'methods', 'namespaces', 'interfaces', 'traits'];
        $wl = is_array($this->data['whitelist'] ?? null) ? $this->data['whitelist'] : [];
        $normWl = [];
        foreach ($wlKeys as $k) {
            $v = $wl[$k] ?? [];
            $normWl[$k] = is_array($v) ? array_values(array_filter(array_map('strval', $v), static fn($x) => $x !== '')) : [];
        }
        $this->data['whitelist'] = $normWl;
        $this->data['level']          = (string) ($this->data['level'] ?? '');
        // layers：分层执行模型的核心。存在时 Obfuscator::run() 走分层分支。
        $this->data['layers']         = is_array($this->data['layers'] ?? null) ? $this->data['layers'] : [];

        $this->data['verbose']       = $b($this->data['verbose']) ?? false;
        $this->data['silence']       = $b($this->data['silence']) ?? false;

        $this->data['salt']     = (string) $this->data['salt'];
        $this->data['copyright'] = (string) $this->data['copyright'];
        $this->data['license_domain'] = (string) ($this->data['license_domain'] ?? '');
        $this->data['license_expire'] = (string) ($this->data['license_expire'] ?? '');
        $this->data['format']   = in_array($this->data['format'], ['text', 'json'], true) ? $this->data['format'] : 'text';

        // 依赖关系修正
        if ($this->data['func_call_enc']) {
            $this->data['func_call'] = true;
        }
        if ($this->data['compress']) {
            $this->data['strip_newline'] = true;
            $this->data['no_comments'] = true;
        }
    }

    public function get(string $key, $default = null)
    {
        return $this->data[$key] ?? $default;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->data;
    }

    /** 从命令行参数（已 parsed 的关联数组）构造配置 */
    public static function fromCli(array $parsed): self
    {
        return new self($parsed);
    }

    /** 从 JSON 配置文件构造配置 */
    public static function fromJsonFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("配置文件不存在: {$path}");
        }
        $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($json)) {
            throw new RuntimeException("配置文件内容必须是 JSON 对象: {$path}");
        }
        return new self($json);
    }

    /**
     * 校验必填项与选项依赖关系，返回错误信息数组（空数组 = 通过）。
     *
     * 除必填的 --input 外，重点拦截"配了却不生效/配错了静默降级"的组合：
     *  - --config 指向的文件必须存在（缺失时不能静默退化成散装 CLI 模式）
     *  - --vm 必须配 --salt：空盐时 VM 密钥由公开公式派生，等同无密钥
     *  - VM 层专属选项（--vm-p8 / --vm-keychain / ...）未开 --vm 时不生效
     *  - --vm-linker 指向的模块目录必须存在
     *  - --license-expire 必须可被 strtotime 解析
     */
    public function validate(): array
    {
        $errors = [];
        $input = (string) ($this->data['input'] ?? '');
        if ($input === '') {
            $errors[] = '缺少必填参数 --input';
        } elseif (!file_exists($input)) {
            $errors[] = '输入路径不存在: ' . $input;
        }
        // --config 指向的文件必须存在：缺失时不能静默按散装参数构建
        if (!empty($this->data['config']) && !is_file((string) $this->data['config'])) {
            $errors[] = '配置文件不存在: ' . $this->data['config'];
        }
        // --vm 必须配 --salt：空盐下 VM 密钥 = sha256("|vm-key|…")，可被离线推导
        if (!empty($this->data['vm']) && trim((string) $this->data['salt']) === '') {
            $errors[] = '启用 --vm 时必须同时指定 --salt（空盐时 VM 密钥按公开公式派生，保护强度等同于无密钥）';
        }
        // VM 层专属选项未开 --vm 时静默不生效，容易误判为已加固
        if (empty($this->data['vm'])) {
            $stray = [];
            foreach (['vm_p8', 'vm_keychain', 'vm_builtin_replace', 'vm_morph', 'vm_flatten', 'vm_state_machine'] as $k) {
                if (!empty($this->data[$k])) {
                    $stray[] = '--' . str_replace('_', '-', $k);
                }
            }
            // 注意 vm_super_isa 不列入：它默认值 >0，且分层档位由 shell:vm 层消费，
            // 并非「必须显式 --vm」。列入会导致所有 level 档位误报。
            foreach (['vm_junk', 'vm_fake_fog', 'vm_probe'] as $k) {
                if ((int) ($this->data[$k] ?? 0) > 0) {
                    $stray[] = '--' . str_replace('_', '-', $k);
                }
            }
            if ((string) ($this->data['vm_linker'] ?? '') !== '') {
                $stray[] = '--vm-linker';
            }
            if ($stray !== []) {
                $errors[] = '以下选项依赖 --vm，未开启 --vm 时不会生效: ' . implode('、', $stray);
            }
        }
        // --vm-linker 指向的模块目录必须存在
        if (!empty($this->data['vm_linker']) && !is_dir((string) $this->data['vm_linker'])) {
            $errors[] = '--vm-linker 目录不存在: ' . $this->data['vm_linker'];
        }
        // --license-expire 必须可解析（解析失败时授权守卫会静默跳过有效期校验）
        if (!empty($this->data['license_expire'])
            && strtotime((string) $this->data['license_expire']) === false) {
            $errors[] = '--license-expire 时间无法解析: ' . $this->data['license_expire'];
        }
        return $errors;
    }

    /**
     * 从等级预设构造配置。预设是一份"完整分层定义"（见 src/config.presets.php），
     * 加载后把 $overrides（CLI 覆盖项）合并到 data；预设的 layers 原样落进 data['layers']。
     */
    public static function fromPreset(string $name, array $overrides = []): self
    {
        $presets = require __DIR__ . '/config.presets.php';
        if (!isset($presets[$name])) {
            throw new RuntimeException("未知等级预设: {$name}（可用: " . implode(', ', array_keys($presets)) . '）');
        }
        $preset = $presets[$name];
        $layers = $preset['layers'] ?? [];
        // 把 preset 里的标量元数据（如有）并入 defaults，再叠加 CLI 覆盖
        $meta = array_diff_key($preset, ['layers' => true]);
        $data = array_merge($meta, $overrides);
        $data['layers'] = $layers;
        $data['level'] = $name;
        // 预设含 class 层 on:true → 提升为全局 class_obf（单文件模式按预设意图书该类混淆）。
        // 总开关仍是全局 class_obf：工程模式由 ProjectBuilder 强制 false 覆盖，二者不冲突；
        // 用户显式 --class-obf 已在 $overrides 中，array_merge 顺序保证覆盖预设的提升值。
        if (empty($data['class_obf'])) {
            foreach ($layers as $layer) {
                if (($layer['name'] ?? '') === 'class' && !empty($layer['params']['on'])) {
                    $data['class_obf'] = true;
                    break;
                }
            }
        }
        return new self($data);
    }

    /**
     * 从已解析的分层数组构造配置（JSON / PHP 配置共用）。数组顶层需含 "layers"
     * 数组（每项 {name,params,inject}），可选 "salt" / 其它标量覆盖项。
     * 校验每层 name 在注册表中，否则抛错；每层 params 经 LayerDescriptor::validate()
     * 检查（未知参数/越界值记入 layer_warnings，构建时由 Logger 输出，不阻断）。
     */
    public static function fromLayeredArray(array $json): self
    {
        if (!isset($json['layers']) || !is_array($json['layers'])) {
            throw new RuntimeException('分层配置必须包含顶层 layers 数组');
        }
        $known = LayerRegistry::names();
        $warnings = [];
        foreach ($json['layers'] as $i => $layer) {
            $ln = $layer['name'] ?? null;
            if (!is_string($ln) || !isset($known[$ln])) {
                throw new RuntimeException("分层配置第 {$i} 层 name 无效或未知: " . var_export($ln, true));
            }
            $params = is_array($layer['params'] ?? null) ? $layer['params'] : [];
            foreach (LayerDescriptor::validate($ln, $params) as $w) {
                $warnings[] = $w;
            }
        }
        $data = array_diff_key($json, ['layers' => true]);
        $data['layers'] = $json['layers'];
        $data['layer_warnings'] = $warnings;
        // 含 class 层 on:true → 同样提升为全局 class_obf（与预设同规则）。
        if (empty($data['class_obf'])) {
            foreach ($json['layers'] as $layer) {
                if (($layer['name'] ?? '') === 'class' && !empty($layer['params']['on'])) {
                    $data['class_obf'] = true;
                    break;
                }
            }
        }
        return new self($data);
    }

    /**
     * 从自定义分层 JSON 构造配置（--config 指向 .json 时）。详见 fromLayeredArray。
     */
    public static function fromLayeredJson(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("分层配置文件不存在: {$path}");
        }
        $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($json)) {
            throw new RuntimeException("分层配置文件内容必须是 JSON 对象: {$path}");
        }
        return self::fromLayeredArray($json);
    }

    /**
     * 从 PHP 数组配置文件构造配置（--config 指向 .php 时）。文件需 return 一个数组，
     * 可直接用 PHP 表达式 / 注释，便于维护；与 JSON 配置语义完全一致
     * （含顶层 layers 即走分层分支，否则作普通标量配置）。
     */
    public static function fromPhpFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("PHP 配置文件不存在: {$path}");
        }
        $raw = require $path;
        if (!is_array($raw)) {
            throw new RuntimeException("PHP 配置文件必须 return 一个数组: {$path}");
        }
        if (isset($raw['layers'])) {
            return self::fromLayeredArray($raw);
        }
        return new self($raw);
    }

    /** @return array<int,array{name:string,params:array,inject:array}> */
    public function getLayers(): array
    {
        $out = [];
        foreach ($this->data['layers'] ?? [] as $layer) {
            $out[] = [
                'name'   => (string) ($layer['name'] ?? ''),
                'params' => is_array($layer['params'] ?? null) ? $layer['params'] : [],
                'inject' => is_array($layer['inject'] ?? null) ? $layer['inject'] : [],
            ];
        }
        return $out;
    }

    public function hasLayers(): bool
    {
        return count($this->data['layers'] ?? []) > 0;
    }

    /**
     * v1.2.7：替换当前分层列表（用于按文件特性动态裁剪，如混写模板跳过激进变换层）。
     * @param array<int,array{name:string,params:array,inject:array}> $layers
     */
    public function setLayers(array $layers): void
    {
        $this->data['layers'] = $layers;
    }
}
