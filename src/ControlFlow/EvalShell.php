<?php
/**
 * EVAL 虚拟加壳（EvalShell）v2
 *
 * v1 弱点（外部测评指出）：多层 eval 只是"压缩 + base64"，嵌套纯静态，
 * 攻击者用一条正则提取所有 base64_decode('...') 即可逐层拆开。
 *
 * v2 对策（每层随机组合，构建时可复现）：
 *   1) 载荷方案随机：
 *        A. gzdeflate + base64（传统）
 *        B. XOR 流加密（密钥 = sha256(seed) 前 8 字节，seed 前置随载荷存储，
 *           密钥本身不再单独明写）+ base64
 *        C. gzdeflate 后再 XOR（双变换）+ base64
 *        D. strrev + gzdeflate + base64
 *   2) 载荷分片乱序：base64 串切成 3~5 片，存入若干"拟真命名"变量，
 *      运行期按正确顺序拼接。正则提取单条 base64 的套路直接失效；
 *   3) 诱饵变量：插入 1 个永不适用的随机 base64 串，毒化"解码全部 base64"的批量工具。
 *
 * 随机性来源：salt 非空时全部由 salt 派生（同一 salt + 同一输入 => 逐字节可复现）；
 * salt 为空时使用真随机（避免"全用户同构"的指纹）。
 */

declare(strict_types=1);

final class EvalShell
{
    public function __construct(
        private Salt $salt,
        private Logger $logger
    ) {
    }

    /**
     * @param int $idxOffset 层方案序号偏移：外部逐层包裹（每层间插入内联）时用，
     *        保证第 i 层拿到与一次性 wrap($code, $layers) 相同的派生方案。
     */
    public function wrap(string $code, int $layers, int $idxOffset = 0, bool $forcePropagate = false): string
    {
        $layers = max(1, $layers);
        $style = new NameStyle($this->salt);
        $cur = $code;

        // 顶层 return（provider / event / middleware / service 等"return 数组"文件）：
        // `include` 的调用方靠文件顶层 return 拿到数组（如 ThinkPHP App::bind(include provider.php)）。
        // 壳体 @eval(...) 会把该 return 变成"从 eval 返回"、值被丢弃，include 退化为返回 1 →
        // 框架致命。修法不是跳过壳，而是【返回值透传】：载荷有顶层 return 时，每层壳尾改写为
        // `return @eval($d);`——eval 的返回值经层层 return 透传到文件顶层，语义与原生 include
        // 完全一致，壳层保护完整保留（多层时内层的 return 位于外层 eval 内，逐层向上冒泡）。
        // v1.2.7：分层管线前置壳层 + token 层会把顶层 return 编码进字符串，本层重新检测得到
        // 假阴性。由 runLayered 依据原始输入给出的 $forcePropagate 优先，跨壳层稳定透传。
        $probe = preg_replace('/^\s*<\?php/i', '', $cur, 1);
        $probe = preg_replace('/\?>\s*$/', '', $probe);
        $propagate = $forcePropagate || TokenScan::hasTopLevelReturn((string) $probe);

        for ($i = 0; $i < $layers; $i++) {
            $inner = preg_replace('/^\s*<\?php/i', '', $cur, 1);
            $inner = preg_replace('/\?>\s*$/', '', $inner);
            if ($inner === '') {
                $inner = ' ';
            }
            $cur = "<?php " . $this->buildLayer($inner, $i + $idxOffset, $style, $propagate);
        }
        $this->logger->debug("已应用 EVAL 加壳 v2（{$layers} 层" . ($propagate ? '，返回值透传' : '') . '）');
        return $cur;
    }

    private function buildLayer(string $inner, int $idx, NameStyle $style, bool $propagate = false): string
    {
        $scheme = $this->pick('eval-scheme-' . $idx, 0, 3);
        $seed = $this->bytes('eval-seed-' . $idx, 8);

        // 临时变量用逐层独立拟真名，避免嵌套 eval / INCLUDE_RT 桥接共享局部作用域时
        // 与宿主帧变量或其他壳层临时变量同名覆盖（与 AntiStrip 的策略一致）。
        $vP = $style->varName('eval-p-' . $idx);
        $vD = $style->varName('eval-d-' . $idx);
        $vR = $style->varName('eval-r-' . $idx);
        $vK = $style->varName('eval-k-' . $idx);
        $vX = $style->varName('eval-x-' . $idx);

        switch ($scheme) {
            case 0: // gzdeflate + base64
                $payload = base64_encode((string) gzdeflate($inner, 9));
                $decode = $vD . '=gzinflate(base64_decode(' . $vP . '));';
                break;
            case 1: // XOR 流加密（密钥由 seed 派生，不单独存储）
                $k = substr(hash('sha256', $seed, true), 0, 8);
                $payload = base64_encode($seed . $this->xorStr($inner, $k));
                $decode = $vR . '=base64_decode(' . $vP . ');'
                    . $vK . '=substr(hash(\'sha256\',substr(' . $vR . ',0,8),true),0,8);'
                    . $vX . '=substr(' . $vR . ',8);'
                    . $vD . '=' . $vX . '^substr(str_repeat(' . $vK . ',(int)(strlen(' . $vX . ')/8)+2),0,strlen(' . $vX . '));';
                break;
            case 2: // gzdeflate 后再 XOR（双变换）
                $k = substr(hash('sha256', $seed, true), 0, 8);
                $payload = base64_encode($seed . $this->xorStr((string) gzdeflate($inner, 9), $k));
                $decode = $vR . '=base64_decode(' . $vP . ');'
                    . $vK . '=substr(hash(\'sha256\',substr(' . $vR . ',0,8),true),0,8);'
                    . $vX . '=substr(' . $vR . ',8);'
                    . $vX . '=' . $vX . '^substr(str_repeat(' . $vK . ',(int)(strlen(' . $vX . ')/8)+2),0,strlen(' . $vX . '));'
                    . $vD . '=gzinflate(' . $vX . ');';
                break;
            default: // strrev + gzdeflate + base64
                $payload = base64_encode(strrev((string) gzdeflate($inner, 9)));
                $decode = $vD . '=gzinflate(strrev(base64_decode(' . $vP . ')));';
                break;
        }

        // ---- 分片乱序 + 诱饵变量 ----
        $parts = $this->chunk($payload, $this->pick('eval-chunks-' . $idx, 3, 5), $idx);
        $vars = [];
        foreach ($parts as $j => $part) {
            $vars[$j] = $style->varName('eval-seg-' . $idx . '-' . $j);
        }
        $decoy = $style->varName('eval-decoy-' . $idx);

        $src = '';
        // 确定性洗牌：同 salt 复现同一顺序（空 salt 才真随机）
        $order = $this->salt->shuffle(range(0, count($parts) - 1), 'eval-order-' . $idx);
        foreach ($order as $j) {
            $src .= $vars[$j] . "='" . $parts[$j] . "';";
        }
        // 诱饵：随机 base64 串，永不使用，毒化"解码全部 base64"的批量工具
        $src .= $decoy . "='" . base64_encode($this->bytes('eval-decoy-' . $idx, 48)) . "';";
        $src .= $vP . '=' . $vars[0];
        for ($j = 1; $j < count($parts); $j++) {
            $src .= '.' . $vars[$j];
        }
        $src .= ';' . $decode . ($propagate ? 'return @eval(' . $vD . ');' : '@eval(' . $vD . ');');
        return $src;
    }

    /** salt 非空时确定性选择，为空时真随机（避免同构指纹） */
    private function pick(string $label, int $min, int $max): int
    {
        return $this->salt->isEmpty()
            ? random_int($min, $max)
            : $this->salt->deriveInt($label, $min, $max);
    }

    private function bytes(string $label, int $n): string
    {
        return $this->salt->isEmpty()
            ? random_bytes($n)
            : $this->salt->derive($label, $n);
    }

    /** 把字符串切成 n 片（随机切点），保证每片非空 */
    private function chunk(string $s, int $n, int $idx = 0): array
    {
        $n = max(1, $n);
        if ($n === 1 || strlen($s) < $n * 2) {
            return [$s];
        }
        $cuts = [];
        $prev = 0;
        for ($i = 0; $i < $n - 1; $i++) {
            $lo = $prev + 1;
            $hi = strlen($s) - ($n - 1 - $i) - 1;
            $cut = $this->pick('eval-cut-' . $idx . '-' . $i, $lo, max($lo, $hi));
            $cuts[] = $cut;
            $prev = $cut;
        }
        $parts = [];
        $last = 0;
        foreach ($cuts as $c) {
            $parts[] = substr($s, $last, $c - $last);
            $last = $c;
        }
        $parts[] = substr($s, $last);
        return $parts;
    }

    /** 重复密钥 XOR（与运行期解法一致） */
    private function xorStr(string $data, string $key): string
    {
        if ($data === '') {
            return '';
        }
        $ks = str_repeat($key, (int) (strlen($data) / max(1, strlen($key))) + 2);
        return $data ^ substr($ks, 0, strlen($data));
    }
}
