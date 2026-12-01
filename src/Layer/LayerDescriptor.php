<?php
/**
 * 分层描述系统（LayerDescriptor）
 *
 * 每一层壳的"权威 schema"：类型、中文标签、说明、可自定义参数表。
 * 三类消费者共用同一份定义：
 *   - GUI：据此渲染"层列表 + 参数编辑器"（每层独立可定制）；
 *   - CLI / preset / 分层 JSON：据此校验与补全参数（未知参数告警、缺参数取默认）；
 *   - Obfuscator::layerConfig()：据此把层参数映射为内部配置键。
 *
 * 参数类型：
 *   bool   复选框
 *   int    整数（min/max 夹取）
 *   select 单选（options 为 [值 => 显示名]；值 '' 表示关闭）
 *   text   单行文本
 *   code   多行代码（注入层专用）
 *   list   逗号分隔列表（如 probes 多选）
 *
 * 新增层参数的标准流程：改这里 → 在 Obfuscator::layerConfig() 加映射 →
 * 在对应壳实现里读取。三处不改齐时 validate() 会告警，不会静默失效。
 */

declare(strict_types=1);

final class LayerDescriptor
{
    public const T_BOOL   = 'bool';
    public const T_INT    = 'int';
    public const T_FLOAT  = 'float';
    public const T_SELECT = 'select';
    public const T_TEXT   = 'text';
    public const T_CODE   = 'code';
    public const T_LIST   = 'list';

    /**
     * 全部层定义（有序：token 级 → shell → 特殊）。
     * @return array<string,array{
     *   kind:string, label:string, desc:string,
     *   params:array<string,array{label:string,type:string,default:mixed,min?:int,max?:int,options?:array<string,string>,hint?:string}>,
     *   tags:array<int,string>
     * }>
     */
    public static function all(): array
    {
        return [
            // ===================== token 级层（作用于同一 token 流，按序累积）=====================
            'var' => [
                'kind'  => 'token',
                'label' => '变量名混淆',
                'desc'  => '把全部局部/全局变量重命名为拟真随机名（无 _awa 指纹）',
                'params' => [
                    'length' => ['label' => '名称长度', 'type' => self::T_INT, 'default' => 8, 'min' => 4, 'max' => 32, 'hint' => '4-32'],
                ],
                'tags' => ['基础'],
            ],
            'varpack' => [
                'kind'  => 'token',
                'label' => '最外层变量内容编码',
                'desc'  => '全局作用域（不在函数/类体内）赋值语句右侧的字符串字面量，拆成 2~6 段'
                    . '常量拼接：$cfg = \'pro\'.\'duction\'。（编译期折叠，运行期零指令）'
                    . '是"极其廉价"的一层：不产生函数调用、不改变运行特征，'
                    . '专治文件开头那一片一眼可读的配置串 / SQL / 密钥表',
                'params' => [
                    'segments' => ['label' => '最多拆分段数', 'type' => self::T_INT, 'default' => 3, 'min' => 2, 'max' => 6,
                                   'hint' => '每串最多拆成几段常量再拼接（2=最少，6=最碎）'],
                    'min'      => ['label' => '最短长度', 'type' => self::T_INT, 'default' => 3, 'min' => 0, 'max' => 64,
                                   'hint' => '短于该字节数的字符串不拆（0=不限制）'],
                ],
                'tags' => ['基础', '编码', '廉价'],
            ],
            'func' => [
                'kind'  => 'token',
                'label' => '函数名混淆',
                'desc'  => '重命名自定义函数；可选调用点改写与编码',
                'params' => [
                    'length' => ['label' => '名称长度', 'type' => self::T_INT, 'default' => 10, 'min' => 4, 'max' => 32, 'hint' => '4-32'],
                    'call'   => ['label' => '调用点改写', 'type' => self::T_BOOL, 'default' => true, 'hint' => '调用处同步改为新名'],
                    'enc'    => ['label' => '调用点编码', 'type' => self::T_BOOL, 'default' => false, 'hint' => '调用名再做一层编码还原'],
                ],
                'tags' => ['基础'],
            ],
            'class' => [
                'kind'  => 'token',
                'label' => '类/成员混淆',
                'desc'  => '重命名类名、方法名与属性名',
                'params' => [
                    'on' => ['label' => '启用', 'type' => self::T_BOOL, 'default' => true],
                ],
                'tags' => ['基础'],
            ],
            'controlflow' => [
                'kind'  => 'token',
                'label' => '控制流混淆',
                'desc'  => '分支扁平化 + GOTO 迷宫，静态分析失效',
                'params' => [
                    'cfg'      => ['label' => '平坦化强度', 'type' => self::T_SELECT, 'default' => 'medium',
                                   'options' => ['' => '关闭', 'low' => 'low', 'medium' => 'medium', 'high' => 'high']],
                    'goto'     => ['label' => 'GOTO 层数', 'type' => self::T_INT, 'default' => 1, 'min' => 0, 'max' => 5, 'hint' => '0=关闭'],
                    'goto_cpx' => ['label' => 'GOTO 复杂度', 'type' => self::T_INT, 'default' => 4, 'min' => 0, 'max' => 16, 'hint' => '每个函数的迷宫跳转密度'],
                    'trap'     => ['label' => '诱饵死状态', 'type' => self::T_INT, 'default' => 2, 'min' => 0, 'max' => 4, 'hint' => '每个分派器注入的不可达分支数（0=关闭），强行跳入即自锁'],
                ],
                'tags' => ['控制流'],
            ],
            'number' => [
                'kind'  => 'token',
                'label' => '数字编码',
                'desc'  => '数字常量改写为等价的十六进制/运算表达式',
                'params' => [
                    'on' => ['label' => '启用', 'type' => self::T_BOOL, 'default' => true],
                ],
                'tags' => ['编码'],
            ],
            'string' => [
                'kind'  => 'token',
                'label' => '字符串编码',
                'desc'  => '字符串字面量编码后运行时还原，明文不可见',
                'params' => [
                    'xor'    => ['label' => 'XOR 密钥装配', 'type' => self::T_BOOL, 'default' => true, 'hint' => '密钥运行时装配，不明文落地'],
                    'length' => ['label' => '按长度分段', 'type' => self::T_INT, 'default' => 8, 'min' => 0, 'max' => 64, 'hint' => '每 N 字符一段（0=不按长度）'],
                    'split'  => ['label' => '拆分份数', 'type' => self::T_INT, 'default' => 1, 'min' => 1, 'max' => 8, 'hint' => '整串拆成 N 段（1=不拆）'],
                ],
                'tags' => ['编码'],
            ],
            'comment' => [
                'kind'  => 'token',
                'label' => '注释清除',
                'desc'  => '移除全部注释，消除线索',
                'params' => [],
                'tags' => ['清理'],
            ],
            'token' => [
                'kind'  => 'token',
                'label' => 'Token 形态混淆',
                'desc'  => '关键字大小写随机化 / 字面量等价形态 / 引号翻转 / heredoc 化，杀死 grep 特征',
                'params' => [
                    'case'    => ['label' => '关键字大小写', 'type' => self::T_BOOL, 'default' => true, 'hint' => 'ecHo/WhIlE/fUnCtIoN，反关键字 grep'],
                    'literal' => ['label' => '字面量形态', 'type' => self::T_BOOL, 'default' => true, 'hint' => 'true→!0、false→!1、array()→[]'],
                    'quote'   => ['label' => '引号翻转', 'type' => self::T_BOOL, 'default' => true, 'hint' => "'abc'↔\"abc\"（安全时）"],
                    'heredoc' => ['label' => 'heredoc 化', 'type' => self::T_BOOL, 'default' => false, 'hint' => '纯字面量串改写为 nowdoc 形态'],
                    'decoy'   => ['label' => '诱饵注释数', 'type' => self::T_INT, 'default' => 3, 'min' => 0, 'max' => 50, 'hint' => '顶层误导性注释（0=关闭）'],
                ],
                'tags' => ['形态'],
            ],
            'stat' => [
                'kind'  => 'token',
                'label' => '语句拆分',
                'desc'  => '复合语句拆为多条单语句，打乱结构',
                'params' => [],
                'tags' => ['结构'],
            ],
            'anti_ast' => [
                'kind'  => 'token',
                'label' => '深度反AST',
                'desc'  => '语句位的 echo/print/return 常量字面量改写为"累加器 + 恒等表达式"（如 strlen(md5(1)) 积木），源码里再见不到裸数字/裸串；改写前后语义逐字节等价（构建期校验），不通过则原样保留',
                'params' => [],
                'tags' => ['反分析'],
            ],
            'constfold' => [
                'kind'  => 'token',
                'label' => '编译时优化（常量折叠）',
                'desc'  => '把「简单但费力」的纯字面量运算在构建期算完，就地折成结果：60*60*24 → 86400、'
                    . '1024*1024+512 → 1049088、\'a\'.\'b\'.\'c\' → \'abc\'。'
                    . '运行时不再做这些计算（省指令、零额外开销），同时让源码里看不到原始计算过程（干扰人工阅读）。'
                    . '只对纯字面量求值：任何变量/函数/成员访问都终止表达式；除零、溢出、超长结果一律跳过；'
                    . '遵守 PHP 8 运算符优先级与右结合（2+3*4=14、2**3**2=512），折叠后仍是字面量，常量上下文同样合法。'
                    . '必须排在 logic 之前（先把计算做完，再让逻辑层去混淆结果，否则适得其反）',
                'params' => [
                    'level' => ['label' => '折叠强度', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 3,
                                'hint' => '1=仅 + - * 与字符串拼接 2=+ / % ** 与位运算 3=全量'],
                ],
                'tags' => ['优化', '反分析'],
            ],
            'funcsplit' => [
                'kind'  => 'token',
                'label' => '函数型代码打散',
                'desc'  => '把一节 PHP 代码提取成函数封装并原位调用（v1.2.6 起不再只限 echo/print）：'
                    . '等级 2 覆盖 return、纯表达式语句（函数调用/方法调用/new）；等级 3 再覆盖'
                    . '数组/属性写回、复合赋值、unset、自增自减（已定义变量才引用传参）。'
                    . '未定义变量一律值传参以免吞掉 Warning；控制流/闭包/插值串/$this/超全局整条跳过。'
                    . '多命名空间 / bracket 命名空间 / __halt_compiler 文件整文件跳过',
                'params' => [
                    'level' => ['label' => '打散等级', 'type' => self::T_INT, 'default' => 1, 'min' => 1, 'max' => 3,
                                'hint' => '1=仅 echo/print 2=+return/纯表达式语句 3=+写回语句与多句合并'],
                    'max'   => ['label' => '单文件上限', 'type' => self::T_INT, 'default' => 64, 'min' => 0, 'max' => 512,
                                'hint' => '每个文件最多提取多少个函数（0=关闭）'],
                ],
                'tags' => ['反分析', '结构'],
            ],
            'decoy' => [
                'kind'  => 'token',
                'label' => '多变恒真三分支诱饵',
                'desc'  => '把真语句改写成 if/elseif/else（或 switch）三分支：真条件取自 12 种'
                    . '「看似业务校验」的恒真式（strlen>=0、crc32&1∈{0,1}、substr 返回 string…），'
                    . '另两个分支用形近假值且恒不可达；真分支做同理替换（变量替变量、字符串替字符串）。'
                    . '绝不出现 ($v===$v)||($v!==$v) 这类一眼假的恒真式',
                'params' => [
                    'level' => ['label' => '诱饵密度', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 3,
                                'hint' => '1=约 12% 2=约 25% 3=约 45% 的可选语句被改写'],
                ],
                'tags' => ['反分析', '控制流', '诱饵'],
            ],
            'envgate' => [
                'kind'  => 'token',
                'label' => '运行时环境门闩',
                'desc'  => '文件开头取一次运行期事实（PHP 版本、当前时间、是否装了 xdebug/dbg、'
                    . '是否被 include 进测试脚本），据此派生一个带自增计数器的环境指纹，'
                    . '把 echo/print 包成两路等价分支。要点：'
                    . '① 条件不是 ($x^$x)===0 这类自消恒等式，而是"要到运行期才知道答案"的环境问题，'
                    . '静态侧无法剪枝；② 计数器让同一表达式第二次求值结果不同于第一次，'
                    . '迭代式常量折叠/符号执行会在第二轮自我污染；③ 两支输出逐字节相同，走哪支都正确，'
                    . '但被 xdebug 接管时走的是另一支 —— 动态插桩跟踪到的路径在线上复现不了。'
                    . '成本：文件级 4 次 O(1) 探针 + 每条门闩 3~4 个位运算，远低于 strlen(md5()) 积木',
                'params' => [
                    'max'     => ['label' => '单文件包裹上限', 'type' => self::T_INT, 'default' => 8, 'min' => 0, 'max' => 512,
                                  'hint' => '每个文件最多把多少条 echo/print 包成两路等价分支（0=只留文件级探针）'],
                    'version' => ['label' => 'PHP 版本识别', 'type' => self::T_BOOL, 'default' => true,
                                  'hint' => 'PHP_VERSION_ID 参与环境指纹（运行期常量，换机器取值不同）'],
                    'time'    => ['label' => '时间识别', 'type' => self::T_BOOL, 'default' => true,
                                  'hint' => 'time() 参与环境指纹（文件级只取一次）'],
                    'debug'   => ['label' => '反调试布尔', 'type' => self::T_BOOL, 'default' => true,
                                  'hint' => '把"是否处于 xdebug/dbg 等调试环境"算成一个布尔变量并参与判断'],
                    'include' => ['label' => 'include 探测', 'type' => self::T_BOOL, 'default' => true,
                                  'hint' => '是否被别的脚本 include 进来（测试脚本包裹会改变分支走向）'],
                ],
                'tags' => ['反分析', '反调试', '环境'],
            ],
            'logic' => [
                'kind'  => 'token',
                'label' => '超激进逻辑变换',
                'desc'  => '任意位置表达式的类型安全恒等重组（数字 / 一元 ! / 比较 / 布尔），强度 3 再把简单赋值与 echo 展开成「创建两个临时变量 → 串计算 → 跨语句复用」的互相牵连变量网；新变量被 var 层一并重命名。全部改写经样本值代入校验，产物逐字节等价',
                'params' => [
                    'intensity' => ['label' => '变换强度', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 3,
                                    'hint' => '1=数字/! 2=+比较/布尔 3=+临时变量缠结'],
                    'decoy'     => ['label' => '多分支诱饵', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '把部分 echo 派生成真假分支，else 输出派生假值（普通档，安全）'],
                    'fake_tail' => ['label' => '末尾假值', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '作用域末尾给临时变量赋随机数字/字符串（普通档，安全）'],
                    'extreme'   => ['label' => '高级破坏档', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '用户变量「保存→假值→恢复」，最终值不变但可能定义原本未定义变量（默认关）'],
                    'minify'    => ['label' => '压行', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '删除空白/注释压成最少行'],
                    'wild'      => ['label' => '天马行空加强', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '字符串/整数恒等积木库扩张（双层 base64 / strrev / rot13 组合 / ord/hexdec/bindec / 缠结掩码链），逐值校验保真；ultra 默认开'],
                    'cheap'     => ['label' => '低成本积木', 'type' => self::T_BOOL, 'default' => true,
                                    'hint' => '数字恒等改用「十进制分块 + 位运算」（每条 1~3 条整数指令），替代 strlen(md5())；形态仍随机轮换'],
                ],
                'tags' => ['反分析'],
            ],
            'ws' => [
                'kind'  => 'token',
                'label' => '空白压缩',
                'desc'  => '去换行 + 压缩空白，产物单行化',
                'params' => [],
                'tags' => ['清理'],
            ],
            'dead' => [
                'kind'  => 'token',
                'label' => '死代码注入',
                'desc'  => '插入永不执行的诱饵分支，膨胀分析面',
                'params' => [
                    'density' => ['label' => '密度', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 10, 'hint' => '1-10'],
                ],
                'tags' => ['反分析'],
            ],
            'junk_runtime' => [
                'kind'  => 'token',
                'label' => '动态垃圾指令',
                'desc'  => '真实执行的垃圾运算流（无输出无副作用），干扰动态分析',
                'params' => [
                    'intensity' => ['label' => '强度', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 10, 'hint' => '插入密度'],
                    'fake_b64'  => ['label' => '诱饵 base64', 'type' => self::T_BOOL, 'default' => true, 'hint' => '插入永不解码的诱饵串，毒化批量解码工具'],
                    'fake_echo' => ['label' => '诱饵输出', 'type' => self::T_BOOL, 'default' => true, 'hint' => '经输出缓冲执行后立即清除，不留痕迹'],
                    'tangle'    => ['label' => '执行缠结', 'type' => self::T_BOOL, 'default' => false, 'hint' => '垃圾变量参与真实整数赋值并恒等式抵消，删垃圾即出错'],
                ],
                'tags' => ['反分析'],
            ],
            'semantic' => [
                'kind'  => 'token',
                'label' => '语义等价变换',
                'desc'  => '表达式/布尔/控制流的恒等改写（x*2→x+x、De Morgan、for→while 等），破坏静态模式匹配',
                'params' => [
                    'strength' => ['label' => '变换强度', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 3,
                                   'hint' => '1=算术恒等 2=+布尔/分支 3=+控制流（for→while）'],
                ],
                'tags' => ['反分析'],
            ],

            // ===================== 模块链接（原生路径，非 VM 档位可用）=====================
            'shell:module_link' => [
                'kind'  => 'shell',
                'label' => '模块链接（原生）',
                'desc'  => '把命中 ModuleLinker 清单的函数调用（如 base64_encode/strlen）内联为自包含的原生 PHP 实现，调用点改写、文件路径/include 指令从产物消失；无需 VM 即可启用（low 及以上档位默认开）',
                'params' => [
                    'dir' => ['label' => '模块目录', 'type' => self::T_TEXT, 'default' => '', 'hint' => 'ModuleLinker JSON 清单目录（留空用默认内置模块目录 / --vm-linker 覆盖）'],
                ],
                'tags' => ['模块'],
            ],

            // ===================== 原生状态机（从 VM 字节码层拆出的通用控制流层）=====================
            'statemachine' => [
                'kind'  => 'token',
                'label' => '状态机混淆',
                'desc'  => '与 VM 解耦的原生控制流平坦化：随机状态 ID + 诱饵死状态 + 不透明谓词转移（VM 同款加固，无需 VM 即可用）',
                'params' => [
                    'complexity' => ['label' => '单分派器复杂度', 'type' => self::T_INT, 'default' => 8, 'min' => 2, 'max' => 32, 'hint' => '每个分派器最多容纳的语句数，超出分块'],
                    'passes'     => ['label' => '嵌套层数', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 5, 'hint' => '把上一层每个分派器再分发，形成分发树'],
                    'traps'      => ['label' => '诱饵死状态', 'type' => self::T_INT, 'default' => 2, 'min' => 0, 'max' => 4, 'hint' => '不可达分支数，被强行跳入即自锁'],
                    'opaque'     => ['label' => '不透明谓词', 'type' => self::T_BOOL, 'default' => true, 'hint' => '每条转移包一层恒真谓词（else 指向自锁诱饵），破坏线性还原'],
                ],
                'tags' => ['控制流'],
            ],

            // ===================== shell 层（按序包裹源码字符串）=====================
            'shell:vm' => [
                'kind'  => 'shell',
                'label' => 'VM 虚拟机壳',
                'desc'  => '源码编译为自定义 ISA 字节码，解释器逐条分发执行',
                'params' => [
                    'flatten'     => ['label' => '控制流平坦化', 'type' => self::T_BOOL, 'default' => false, 'hint' => '编译期把函数体改为状态机分发'],
                    'stateMachine' => ['label' => '状态机模式', 'type' => self::T_BOOL, 'default' => false, 'hint' => '最高强度：跳转表 + 指令重排（flatten 的超集）'],
                    'chunks'      => ['label' => '字节码分片', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 16, 'hint' => '分片数越多越难拼还原'],
                    'layers'      => ['label' => 'VM 嵌套层数', 'type' => self::T_INT, 'default' => 1, 'min' => 1, 'max' => 3, 'hint' => '真·嵌套 VM：>=2 时把上一层 VM 产物再 VM 化，复杂度指数级上升'],
                    'modules'     => ['label' => '模块目录', 'type' => self::T_TEXT, 'default' => '', 'hint' => 'ModuleLinker JSON 清单目录：命中清单的函数调用内联进同一 Program，产物无路径痕迹'],
                    'junk'        => ['label' => '字节码垃圾指令', 'type' => self::T_INT, 'default' => 0, 'min' => 0, 'max' => 200, 'hint' => 'VM 字节码级真实垃圾指令段数（每段多字节码），栈平衡无副作用，抗静态分析'],
                    'keychain'       => ['label' => '密钥链分片加密', 'type' => self::T_BOOL, 'default' => false, 'hint' => '分片密钥哈希链派生（ki=sha256(k[i-1]‖i)），运行期顺序推导，单点密钥无法还原其它分片'],
                    'builtinReplace' => ['label' => '内置函数名编码', 'type' => self::T_BOOL, 'default' => false, 'hint' => 'natTbl 内置函数名盐化编码进二进制包、运行期解码，包内无 strlen/array_map 等明文'],
                    'morph'          => ['label' => '解释器运行时变形', 'type' => self::T_BOOL, 'default' => false, 'hint' => '派发叠加独立第二层 scramble，每构建 dispatch 数学不同，消除固定指纹'],
                    'fakeFog'        => ['label' => '诱饵函数', 'type' => self::T_INT, 'default' => 0, 'min' => 0, 'max' => 200, 'hint' => '注入 N 个永不调用的栈平衡假函数，淹没真实 opcode 集合、膨胀函数表'],
                    'probe'          => ['label' => '反分析探针', 'type' => self::T_INT, 'default' => 0, 'min' => 0, 'max' => 50, 'hint' => '反调试/反篡改探针矩阵（xdebug/phpdbg/uopz 检测 + 字节码 crc 自校验），命中即静默停止'],
                    'cpool'          => ['label' => '常量池加密', 'type' => self::T_BOOL, 'default' => true, 'hint' => 'PUSH_C 字面量抽入独立常量池（索引引用），池以独立密钥加密，静态分析看不到明文常量'],
                    'symbols'        => ['label' => '符号名密文', 'type' => self::T_BOOL, 'default' => true, 'hint' => '程序容器内的类名/方法名/变量名/常量名等全部加密落盘，运行期解包还原；静态提取密钥后 strings 也读不到符号名'],
                    'combo'          => ['label' => 'opcode 组合执行', 'type' => self::T_INT, 'default' => 0, 'min' => 0, 'max' => 3, 'hint' => '把单条 opcode 拆成等价多指令序列（0=关，越高越密）'],
                    'isaSplit'       => ['label' => '等价 ISA 拆解', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 4, 'hint' => '同一语义 opcode 造 N 种功能相同的物理码并轮转使用（1=关，2~4=开，零运行开销）'],
                ],
                'tags' => ['VM'],
            ],
            'shell:eval' => [
                'kind'  => 'shell',
                'label' => 'EVAL 多层加壳',
                'desc'  => '多层 eval 壳：每层随机载荷方案 + 分片乱序 + 诱饵变量',
                'params' => [
                    'layers' => ['label' => '层数', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 10, 'hint' => '嵌套 eval 层数'],
                ],
                'tags' => ['壳'],
            ],
            'shell:gz' => [
                'kind'  => 'shell',
                'label' => 'GZ 压缩壳',
                'desc'  => 'gzdeflate + base64 单行压缩壳',
                'params' => [
                    'decoy'  => ['label' => '诱饵载荷', 'type' => self::T_BOOL, 'default' => true, 'hint' => '追加永不使用的诱饵压缩串'],
                    'chunks' => ['label' => '载荷分片', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 6, 'hint' => 'base64 串切片乱序存入变量'],
                ],
                'tags' => ['壳'],
            ],
            'shell:anti_debug' => [
                'kind'  => 'shell',
                'label' => '反调试探针',
                'desc'  => '检测 Xdebug/phpdbg/uopz 等调试分析环境，命中即终止',
                'params' => [
                    'probes'    => ['label' => '探针组', 'type' => self::T_LIST, 'default' => 'ext,func,ini,env,sapi,trace,proc',
                                    'options' => ['ext' => '扩展加载', 'func' => '函数存在', 'ini' => 'ini 项', 'env' => '环境变量',
                                                  'sapi' => 'phpdbg', 'trace' => '调用栈', 'proc' => '进程跟踪（/proc）',
                                                  'shell' => '脱壳检测（外壳绑定）', 'func2' => '调试函数全家族',
                                                  'ini2' => 'xdebug.* ini 全家族'],
                                    'hint' => '逗号分隔，可多选；shell 组需 VM 层才生效（由混淆器自动并入）'],
                    'intensity' => ['label' => '强度', 'type' => self::T_INT, 'default' => 2, 'min' => 1, 'max' => 4,
                                    'hint' => '1=明文内联 2=gz+base64 3=拟真命名 4=叠加 XOR'],
                    'response'  => ['label' => '命中反制', 'type' => self::T_SELECT, 'default' => 'exit',
                                    'options' => ['exit' => '直接终止', 'silent' => '静默擦除输出'],
                                    'hint' => 'silent：判定与反制分离，命中不 exit，改由 shutdown 丢弃输出缓冲，规避守卫点单点 exit 被下断定位'],
                    'multipoint'=> ['label' => '关机复判', 'type' => self::T_BOOL, 'default' => false,
                                    'hint' => '额外注册 shutdown 二次探针判定，覆盖「运行中才 attach」的调试器'],
                ],
                'tags' => ['反调试'],
            ],
            'shell:anti_hook' => [
                'kind'  => 'shell',
                'label' => '防 hook eval',
                'desc'  => 'eval 完整性探针：eval 被换成 echo/print 立即自杀',
                'params' => [
                    'strict' => ['label' => '严格模式', 'type' => self::T_BOOL, 'default' => true, 'hint' => '同时检测可劫持函数的扩展'],
                ],
                'tags' => ['反调试'],
            ],
            'shell:anti_strip' => [
                'kind'  => 'shell',
                'label' => '反剥离互锁壳',
                'desc'  => 'K 层互锁 eval 链：每层 define 一个 salt 派生锚点常量，最内层在 eval 前校验全部锚点网格；抠出/剥离任意内层单独运行 → 锚点缺失 → 静默拒绝执行真实源码。与结构毒化 / 防 hook / 脱壳检测形成纵深',
                'params' => [
                    'depth'    => ['label' => '互锁层数', 'type' => self::T_INT, 'default' => 3, 'min' => 2, 'max' => 6, 'hint' => '嵌套 eval 层数，越多越难整体剥离（2-6）'],
                    'response' => ['label' => '剥离反制', 'type' => self::T_SELECT, 'default' => 'silent',
                                   'options' => ['silent' => '静默拒绝执行', 'exit' => '直接终止'],
                                   'hint' => 'silent：网格校验失败时不执行真实源码、正常结束无输出，令剥离者拿到空结果；exit：命中即终止'],
                ],
                'tags' => ['反剥离'],
            ],
            'shell:anti_tamper' => [
                'kind'  => 'shell',
                'label' => '自校验防篡改',
                'desc'  => '分段链式哈希（salt 派生不等长段边界 + 链整体指纹）+ 掩码自校验 + 三点分散触发（启动守卫 + 两条独立 shutdown 复检）',
                'params' => [
                    'segments'   => ['label' => '分段数', 'type' => self::T_INT, 'default' => 4, 'min' => 2, 'max' => 8, 'hint' => '受护体切分校验段数（边界按 salt 扰动，非等宽）'],
                    'shutdown'   => ['label' => '关机二次校验', 'type' => self::T_BOOL, 'default' => true, 'hint' => 'register_shutdown_function 主体链收尾复检（P2）'],
                    'chain'      => ['label' => '分段链式哈希', 'type' => self::T_BOOL, 'default' => true, 'hint' => 'X[i]=sha1(段‖X[i-1]‖i)，改一段断全链；关闭则退回独立分段 sha1'],
                    'multipoint' => ['label' => '第三触发点', 'type' => self::T_BOOL, 'default' => true, 'hint' => '额外注册独立 shutdown 复检守卫行自校验 + 尾区（P3）'],
                ],
                'tags' => ['反调试'],
            ],
            'shell:license' => [
                'kind'  => 'shell',
                'label' => '授权绑定',
                'desc'  => '按域名 / 有效期授权，越权即终止',
                'params' => [
                    'domain' => ['label' => '授权域名', 'type' => self::T_TEXT, 'default' => '', 'hint' => 'a.com,b.com（留空不校验域名）'],
                    'expire' => ['label' => '到期日期', 'type' => self::T_TEXT, 'default' => '', 'hint' => 'YYYY-MM-DD（留空永不过期）'],
                ],
                'tags' => ['授权'],
            ],
            'shell:structpoison' => [
                'kind'  => 'shell',
                'label' => '结构指纹毒化壳',
                'desc'  => '文件结构指纹参与解密密钥派生：美化/篡改产物 → 密钥错位解出乱码，无可绕过校验分支（毒化而非退出）',
                'params' => [
                    'rounds' => ['label' => 'KDF 轮数', 'type' => self::T_INT, 'default' => 3, 'min' => 1, 'max' => 8, 'hint' => '指纹密钥派生迭代轮数'],
                ],
                'tags' => ['反分析'],
            ],
            'shell:honeypot' => [
                'kind'  => 'shell',
                'label' => '蜜罐函数（钓鱼陷阱）',
                'desc'  => '拟真高价值命名假函数（deriveMasterKey 类），正常永不调用；破解者调用/插桩即触发拖慢 + 返回钓鱼假密钥',
                'params' => [
                    'count' => ['label' => '蜜罐数量', 'type' => self::T_INT, 'default' => 4, 'min' => 0, 'max' => 16, 'hint' => '注入的钓鱼函数个数（0=关闭）'],
                ],
                'tags' => ['反分析'],
            ],
            'shell:newline_poison' => [
                'kind'  => 'shell',
                'label' => '换行缠绕壳（结构毒化配套）',
                'desc'  => '注入大量换行符（= ceil(输入字节数/divisor)，默认 1/5），全部插进代码内部并按每一层壳平均分摊、余量兜底到文件头部；与结构毒化壳/自校验配合——逆向者美化、去空行、删空白即改动密文与指纹 → 解密错位',
                'params' => [
                    'divisor' => ['label' => '字节除数', 'type' => self::T_INT, 'default' => 5, 'min' => 2, 'max' => 64, 'hint' => '换行数 = ceil(输入源码字节数 ÷ 该值)，默认 5（即 1/5）'],
                    'min'     => ['label' => '最少换行', 'type' => self::T_INT, 'default' => 0, 'min' => 0, 'max' => 100000, 'hint' => '换行数下限（0=不设下限）'],
                    'string_ratio' => ['label' => '串内占比', 'type' => self::T_FLOAT, 'default' => 0.4, 'min' => 0.0, 'max' => 1.0, 'hint' => '有多大比例换行嵌进 base64_decode() 载荷字面量（其余散布在 token 边界）'],
                ],
                'tags' => ['反分析'],
            ],

            // ===================== 特殊层 =====================
            'inject' => [
                'kind'  => 'inject',
                'label' => '代码注入',
                'desc'  => '向当前层产物注入自定义 PHP 代码（顶部或尾部注入区）',
                'params' => [
                    'code'       => ['label' => '注入代码', 'type' => self::T_CODE, 'default' => '', 'hint' => '任意 PHP 语句，自动 php -l 校验'],
                    'code_at'    => ['label' => '注入位置', 'type' => self::T_SELECT, 'default' => 'after_shell',
                                     'options' => ['after_shell' => '尾部注入区', 'top' => '文件顶部']],
                    'anti_debug' => ['label' => '附带反调试', 'type' => self::T_BOOL, 'default' => false, 'hint' => '注入前先套一层反调试探针'],
                ],
                'tags' => ['自定义'],
            ],
        ];
    }

    public static function get(string $name): ?array
    {
        $all = self::all();
        return $all[$name] ?? null;
    }

    public static function label(string $name): string
    {
        $d = self::get($name);
        return $d === null ? $name : $d['label'];
    }

    /** @return array<string,array{label:string,type:string,default:mixed,min?:int,max?:int,options?:array<string,string>,hint?:string}> */
    public static function params(string $name): array
    {
        $d = self::get($name);
        return $d === null ? [] : $d['params'];
    }

    /**
     * 该层参数的默认值（用于 preset 补全 / GUI 初始渲染）。
     * @return array<string,mixed>
     */
    public static function defaults(string $name): array
    {
        $out = [];
        foreach (self::params($name) as $k => $p) {
            $out[$k] = $p['default'];
        }
        return $out;
    }

    /**
     * 归一化一层参数：填默认值 + 按类型夹取/清洗。
     * @return array<string,mixed>
     */
    public static function normalize(string $name, array $params): array
    {
        $out = [];
        foreach (self::params($name) as $k => $p) {
            $v = $params[$k] ?? $p['default'];
            switch ($p['type']) {
                case self::T_BOOL:
                    $out[$k] = (bool) $v;
                    break;
                case self::T_INT:
                    $i = (int) $v;
                    if (isset($p['min'])) { $i = max($p['min'], $i); }
                    if (isset($p['max'])) { $i = min($p['max'], $i); }
                    $out[$k] = $i;
                    break;
                case self::T_FLOAT:
                    $f = (float) $v;
                    if (isset($p['min'])) { $f = max((float) $p['min'], $f); }
                    if (isset($p['max'])) { $f = min((float) $p['max'], $f); }
                    $out[$k] = $f;
                    break;
                case self::T_SELECT:
                    $s = (string) $v;
                    $out[$k] = array_key_exists($s, $p['options'] ?? []) ? $s : (string) $p['default'];
                    break;
                case self::T_LIST:
                    $items = is_array($v) ? $v : explode(',', (string) $v);
                    $clean = [];
                    foreach ($items as $it) {
                        $it = trim((string) $it);
                        if ($it !== '' && (!isset($p['options']) || array_key_exists($it, $p['options']))) {
                            $clean[$it] = true;
                        }
                    }
                    $out[$k] = implode(',', array_keys($clean));
                    break;
                default: // text / code
                    $out[$k] = is_string($v) ? $v : (string) $v;
            }
        }
        return $out;
    }

    /**
     * 校验一层参数，返回告警列表（不阻断构建）。
     * @return array<int,string>
     */
    public static function validate(string $name, array $params): array
    {
        $warn = [];
        $d = self::get($name);
        if ($d === null) {
            return ["未知层名: {$name}"];
        }
        $known = self::params($name);
        foreach ($params as $k => $v) {
            if (!isset($known[$k])) {
                $warn[] = "[层 {$name}] 未知参数 {$k}（已忽略）";
                continue;
            }
            $p = $known[$k];
            if ($p['type'] === self::T_SELECT && !array_key_exists((string) $v, $p['options'] ?? [])) {
                $warn[] = "[层 {$name}] 参数 {$k} 取值 '{$v}' 不在选项内（已取默认）";
            }
            if ($p['type'] === self::T_INT) {
                if (isset($p['min']) && (int) $v < $p['min']) {
                    $warn[] = "[层 {$name}] 参数 {$k}={$v} 低于下限 {$p['min']}（已夹取）";
                }
                if (isset($p['max']) && (int) $v > $p['max']) {
                    $warn[] = "[层 {$name}] 参数 {$k}={$v} 高于上限 {$p['max']}（已夹取）";
                }
            }
        }
        return $warn;
    }

    /**
     * GUI 用的层清单（按 kind 分组，保持顺序）。
     * @return array<string,array<int,string>>
     */
    public static function grouped(): array
    {
        $groups = ['token' => [], 'shell' => [], 'inject' => []];
        foreach (array_keys(self::all()) as $n) {
            $groups[self::get($n)['kind']][] = $n;
        }
        return $groups;
    }
}
