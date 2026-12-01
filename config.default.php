<?php
/**
 * 默认配置模板（含全部混淆选项与默认值）
 *
 * 被 src/Config.php 读取作为归一化的基准；CLI 参数与 JSON 配置文件均可覆盖。
 */

declare(strict_types=1);

return [
    // 基础
    'input'        => null,   // 输入文件或目录（必填）
    'output'       => null,   // 输出文件或目录
    'config'       => null,   // 指定 JSON 配置文件路径
    'salt'         => '',     // 混淆盐（空 = 不加盐）
    'repeat'       => 1,      // 重复加密次数

    // 变量
    'var_length'   => 8,      // 变量名混淆后长度
    'var_enc_length' => 0,    // 变量名编码长度别名（>0 时覆盖 var_length）
    'var_split'    => 1,      // 变量值拆分段数（>1 生效）
    // 保留类实例属性名 / 参数名。裸开关模式默认 false（闭世界假设），
    // 而 min/low/mid/high/max/ultra **六档预设默认 true**（见 src/config.presets.php 的
    // $FRAMEWORK_SAFE）：属性名被框架按原文读取（Model::$name 决定表名）、
    // 参数名被路由/DI/命名实参按名匹配，改名会静默错位。--no-var-keep-props /
    // --no-var-keep-params 可对预设显式关掉（仅限封闭代码）。
    'var_keep_props' => false, // 保留类实例属性名（框架应用必须开；预设已默认开）
    'var_keep_params' => false, // 保留函数/方法参数名（框架应用必须开；预设已默认开）

    // 函数
    'func_length'  => 10,     // 函数名混淆后长度
    'func_call'    => false,  // 函数调用混淆（间接调用）
    'func_call_enc' => false, // 函数调用编码（包装名字）

    // 类
    'class_obf'    => false,  // 类名混淆

    // 字符串
    // v1.3.2 最外层变量内容编码（默认开）：全局作用域赋值右侧的字符串字面量拆成
    // 常量拼接（'pro'.'duction'）。PHP 编译期即折叠，运行期零开销，是最廉价的一层。
    // --no-var-pack 关闭；--var-pack-segments=N（2-6）控制每串最多拆几段。
    'var_pack'     => true,
    'var_pack_segments' => 3, // 每串最多拆几段（2-6）
    'var_pack_min' => 3,      // 短于该字节数的串不拆（0=不限制）
    'str_length'   => 0,      // 字符串编码分段长度（0 = 关闭）
    'html'         => false,  // HTML 编码
    'num_enc'      => false,  // 数字编码

    // 编码
    'gz'           => false,  // GZ 压缩编码整段代码

    // 语义等价变换层（表达式/布尔/控制流恒等改写，破坏静态模式匹配）
    'semantic'          => false,  // 是否启用语义等价变换层
    'semantic_strength' => 2,      // 变换强度 1|2|3（越高改写越激进）

    // 优化
    'insert_dead'  => false,  // 插入无用代码
    'no_comments'  => false,  // 移除注释
    'strip_newline' => false, // 去除换行符
    'compress'     => false,  // 代码压缩（去空白/注释）

    // ===== 第三阶段：控制流 / 虚拟加壳 / 反检测 =====
    'cfg'          => '',      // 控制流混淆：low | medium | high
    'goto'         => 0,       // GOTO 混淆嵌套层数
    'goto_cpx'     => 0,       // GOTO 混淆每分发器最大语句数（>1 生效）
    'vm'           => false,   // VM 虚拟机壳
    'vm_jit'       => true,    // VM JIT 友好模式：解释器以可被 OPcache 追踪 JIT 编译的内联栈形式发射（false=回退旧闭包栈，最大兼容）
    'vm_inloop'    => true,    // VM 内反调试：dispatch 循环内每 N 条指令复检调试器/hook 扩展，命中污染 opcode 解码（静默错乱，不显式 exit）
    'vm_selfcheck' => true,    // VM 高级环境自检（脱壳独立执行检测）：解释器初始化校验外壳绑定标记，缺失则污染 opcode 解码（静默错乱）
    'vm_runtime_logic' => true,// v1.2.8：VM 解释器本体的整数字面量用 Logic 恒等式混淆（编译期常量、零运行成本；false=退回十六进制形态）
    'vm_layers'    => 1,       // VM 嵌套层数（真·嵌套 VM）：>=2 时把上一层产物再 VM 化
    'vm_combo'     => 0,       // VM opcode 组合执行强度 0-3（0=关；1-3 越高等价多指令序列越密，抗反编译）
    'decoy' => true,           // v1.2.6 多变恒真三分支诱饵（--decoy；等级 --decoy-level=1|2|3）
    'decoy_level' => 2,
    'vm_isa_split' => 2,       // VM 字节码拆解：同一语义 opcode 的等价 ISA 形态数（1=关，2~4=开，默认 2，零运行开销）
    'vm_super_isa' => 3,       // VM 指令集加速：把高频指令组合并为新 ISA 复合指令的条数（0=关，默认 3；越多越激进）
    'vm_symbols'   => true,    // VM 符号名密文（默认开）：程序容器内的类名/方法名/函数名/变量名/属性名/常量名全部加密落盘、运行期解包还原（--no-vm-symbols 关）
    'eval'         => false,   // EVAL 多层加壳
    'eval_layers'  => 3,       // EVAL 加壳层数
    'anti_debug'   => false,   // 反调试探针
    'anti_hook'    => false,   // 防 hook eval（eval 完整性探针 + 劫持扩展检测）
    'anti_tamper'  => false,   // 自校验防篡改
    'php_version'  => '8.1',   // 目标 PHP 版本（7.4/8.0/8.1/8.2/8.3）
    'opcache'      => false,   // OPcache 辅助编译：产物写出后编译为 Zend 字节码（部分虚拟主机如 EP 支持）
    'str_xor'      => false,   // 字符串运行时异或装配（替代 base64）
    'junk_funcs'   => 0,       // 诱饵函数数量（>0 生效）
    'goto_trap'    => 2,       // GOTO 诱饵死状态数（0-4，每个分派器注入不可达分支）
    'struct_poison' => false,  // 结构指纹毒化壳（指纹进密钥派生；篡改即解出乱码）
    'newline_poison' => false,  // 换行缠绕壳：注入大量换行符纠缠进代码与载荷（配合结构毒化壳/自校验，删空白即出错）
    'newline_poison_divisor' => 2,   // 换行数 = ceil(输入源码字节数 / divisor)，默认 1/2（10KB → 5000 个换行）
    'newline_poison_min' => 0,       // 换行数下限（0=不设下限，仅极小文件可设个位数兜底）
    'honeypot'     => 0,       // 蜜罐函数数量（拟真高价值命名 + 深循环拖慢 + 伪密钥）
    'shell_shield' => true,    // 逐层壳自保护：每层壳的解码逻辑再被外层混淆护住（破一层要先被恶心一层）
    'shell_shield_intensity' => 2, // 自保护语义变换强度 1-3（仅影响语义层；变量重命名始终开启）

    // ===== Confrontation-LLM：反 LLM 静态分析 =====
    'mutual_comments' => true,   // 互斥注释：成对投放互相矛盾的注释（死代码 vs 唯一活路径、归属/版本/覆盖率…），藏在各层壳内部的密文里
    'mutual_intensity' => 2,     // 互斥注释强度 1~3（每层壳投放 3/6/12 簇，簇内 2~4 条紧凑互斥断言）
    'confrontation_llm'       => false, // 注入误导性注释（假 @deprecated/@see/@todo/@fixme + 伪造 CHANGELOG）并散布生僻 CJK，误导 LLM 优先级判断
    'confrontation_intensity' => 2,     // 反 LLM 注入强度 1-3（越大注释越密）

    // 运行时垃圾指令（GeneralJunk，token 层通用垃圾）：真实执行、无副作用、由 salt 确定性复现
    'junk_runtime'   => false, // 启用运行时垃圾指令插入（顶层 flag，旧管线直接调用）
    'junk_intensity' => 1,     // 插入密度 1~10（越大越密）
    'junk_fake_b64'  => true,  // 诱饵 base64（解了不用的孤立串）
    'junk_fake_echo' => true,  // 经输出缓冲执行的伪 echo（不留痕迹）
    'junk_tangle'    => false, // 执行缠结：垃圾值经恒等式缠结进真实整型赋值（删垃圾即出错）

    // 深度反AST：语句位 echo/print/return 的常量字面量改写成"累加器 + 恒等表达式"形式
    'anti_ast'    => false,   // 深度反AST 总开关（默认关，需显式开启：--anti-ast 或分层 JSON 的 anti_ast 层）

    // 超激进逻辑变换（v1.2.2）：任意位置表达式恒等重组 + 临时变量缠结。
    // 散装模式用 --logic / --logic-intensity=1|2|3；分层模式用 logic 层。
    'logic'           => false, // 总开关（默认关，预设按档位显式开启）
    'logic_intensity' => 2,     // 1=数字/! 2=+比较/布尔 3=+临时变量缠结
    // v1.2.4 逐壳层激进变换：每个 shell 壳包裹后，对本层新生成的解码逻辑
    // （内层载荷已被编码为密文串，不会被改动）再施加一次逻辑恒等重组，
    // 使"剥开任一层看到的解码代码"同样是面目全非的恒等表达式。
    'logic_shell'           => false, // 逐壳层逻辑变换总开关（默认关，ultra 预设默认开）
    'logic_shell_intensity' => 2,     // 逐层强度 1-3（默认 2；3 会在每层解码逻辑里启用临时变量缠结）
    'logic_shell_maxlen'    => 512,   // 字符串字面量改写长度上限（字节）：超过则跳过，保护内层密文载荷不被膨胀/改动

    // v1.2.4 天马行空加强：字符串/整数恒等积木的编码形态库随档位扩张（多段嵌套编码、
    // 反转/双层 base64/rot13 组合、ord/hexdec/bindec/abs 积木、缠结掩码链等）。
    // 默认关（保持既有档位行为）；ultra 档默认开，也可由 --logic-wild 独立开启。
    'logic_wild' => false,

    // v1.3.0 低成本恒等积木（默认开）：数字恒等从 strlen(md5('…')) 改成
    // 「十进制分块 + 位运算掩码」，每次求值只要 1~3 条整数指令（原来要跑一遍哈希）。
    // 形态仍按 salt/计数器轮换，静态阅读难度不降。
    'logic_cheap' => true,

    // v1.3.0 函数型代码打散（默认开）：把 echo/print/赋值/纯表达式语句提取成函数再原位调用。
    'func_split'       => true,
    'func_split_level' => 1,   // 1=echo/print 2=+return/纯表达式 3=+写回语句
    'func_split_max'   => 64,  // 单文件最多提取多少个函数（0=关闭）

    // v1.3.0 运行时环境门闩：
    // 文件开头取一次 PHP 版本 / 当前时间 / 是否装了 xdebug·dbg / 是否被 include，
    // 派生一个带自增计数器的环境指纹，把 echo/print 包成两路**等价**分支。
    // 条件不是自消恒等式，静态侧剪不掉；计数器让同一表达式重复求值结果不同；
    // 被 xdebug 接管时走向另一支，动态插桩拿到的路径在线上复现不了。
    //
    // 默认 false：**六档预设（min/low/mid/high/max/ultra）在分层方案里显式开启**，
    // 而裸开关路径（`--vm` / `--var-length=…` 这类散装参数）保持 v1.2.14 语义不变。
    // 原因：裸路径不经过预设的层序（envgate → var → 语义层），直接叠加门闩会在
    // 生成器等自定义 VM 语法上产生语义偏差（tests/hardening_v109.php 实测）。
    // 需要时用 `--envgate` 显式打开。
    'envgate'         => false,
    'envgate_max'     => 8,     // 单文件最多包裹多少条 echo/print（0=只留文件级探针）
    'envgate_version' => true,  // PHP 版本识别（PHP_VERSION_ID）
    'envgate_time'    => true,  // 时间识别（time()，文件级只取一次）
    'envgate_debug'   => true,  // 反调试布尔（xdebug/dbg 是否在场）
    'envgate_include' => true,  // 是否被 include（测试脚本包裹）

    // v1.3.0 状态机：case 标签写成「运行期基址变量 + 偏移」，静态列不出分支表。
    'sm_dynamic_case' => true,

    // 循环内轻量注入（logic 层性能项，默认开）：
    // logic 的常规积木是 strlen(sha1(…)) 这类函数调用形态，落在循环里就从「一次」
    // 放大成「迭代数 × 一次」。开启后，凡是静态可估迭代数超过阈值的循环，条件/步进/
    // 循环体里的字面量都换成运算符级恒等（(N^0) / (0+N) / 'ab'.'cd'）——PHP 编译期
    // 常量折叠，运行期零指令，源码里仍没有裸字面量。循环外与短循环保留完整积木。
    // 常量上下文、跳转层级操作数、函数/闭包/类体内部一律原样保留。
    'logic_loop_light'     => true,
    'logic_loop_threshold' => 20,  // 迭代数 > 此值才降级；短循环保留完整积木
    'logic_loop_hoist'     => true, // 旧键名，等价于 logic_loop_light（保留兼容）

    // v1.2.7 混写模板保护（默认开）：PHP/HTML 交错文件（含 T_INLINE_HTML / 短回显标签）
    // 跳过 logic / decoy 两个激进层——外壳重 token 化时它们会吞掉内联 HTML 字面量，
    // 破坏整站 max 运行逐字节一致。其余 max 强度不变；置 false 可强制开启（不推荐）。
    'mixed_html_skip_aggressive' => true,

    // v1.2.7 工程模式并行构建 worker 数（需 pcntl）：1=串行（默认），上限 256。
    // 全局符号表只建一次，N 个 worker 进程并发混淆不同文件；32 核建议 32。
    'jobs' => 1,

    // v1.2.8 性能优化：
    // loop_fold —— 构建期把"纯计算循环"真实求值折叠成结果字面量，直接消掉运行时的
    //   20 万次迭代。严格 token 白名单 + 迭代上限 + 真实 eval 双校验，任一不确定即原样
    //   保留。默认开；--no-loop-fold 关闭。
    'loop_fold' => true,

    // 白名单：不混淆的目录 / 文件 / 符号。目录模式可整文件跳过（原样拷贝）；符号保留原名。
    // dirs/files 用相对输入目录的路径（file 为精确匹配，dir 为前缀匹配，支持 * 通配）；
    // variables 带或不带 $ 均可；functions/classes 用原名（类支持 FQCN 或短名）；
    // constants/methods 用原标识符（method 形如 Class::method 或裸方法名）；
    // namespaces/interfaces/traits 命中即跳过对应声明混淆。
    'whitelist' => [
        'dirs'       => [],
        'files'      => [],
        'variables'  => [],
        'functions'  => [],
        'classes'    => [],
        'constants'  => [],
        'methods'    => [],
        'namespaces' => [],
        'interfaces' => [],
        'traits'     => [],
    ],

    // ===== 第四阶段：授权绑定 =====
    'license_domain' => '',    // 授权域名（逗号分隔，空=不校验，仅 Web SAPI 生效）
    'license_expire' => '',    // 授权到期时间（Y-m-d [H:i:s]，空=永不过期）

    // 界面 / 输出
    'copyright'    => '',     // 版权注释注入文本
    'no_banner'    => false,  // 关闭文件头引擎信息注入
    'format'       => 'text', // text | json
    'verbose'      => false,  // 详细日志
    'silence'      => false,  // 静默
];
