<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\shedding;

/**
 * The pod's CPU use, in permille of what it may use (2.4+, load shedding).
 * Each sample() returns the use since the previous one, from the first
 * source that answers:
 *  - cgroup v2: cpu.stat usage_usec over the cpu.max quota;
 *  - cgroup v1: cpuacct.usage (ns) over cpu.cfs_quota_us / cpu.cfs_period_us;
 *  - /proc/stat: busy over total jiffies of the host.
 * No quota (cpu.max "max", cfs_quota_us -1) means all host CPUs. File
 * locations are constructor arguments so tests can use fixture folders.
 */
final class CpuSampler {
    private ?string $source = null;
    /** @var array{0: float, 1: float}|null previous [usage, time or total] */
    private ?array $last = null;

    public function __construct(
        private readonly string $cgroupRoot = '/sys/fs/cgroup',
        private readonly string $procStat = '/proc/stat',
        private readonly ?float $hostCpus = null,
    ) {
    }

    /** 'cgroup v2', 'cgroup v1', 'proc' or 'none'. */
    public function source(): string {
        return $this->source ??= match (true) {
            is_readable($this->cgroupRoot . '/cpu.stat') && is_readable($this->cgroupRoot . '/cpu.max') => 'cgroup v2',
            $this->v1Usage() !== null => 'cgroup v1',
            is_readable($this->procStat) => 'proc',
            default => 'none',
        };
    }

    /**
     * CPU use since the previous call, 0..1000; null on the first call or
     * when nothing can be read.
     *
     * @param int $nowNs a monotonic time (hrtime(true))
     */
    public function sample(int $nowNs): ?int {
        $read = $this->read($nowNs);
        if ($read === null) {
            return null;
        }
        $prev = $this->last;
        $this->last = $read;
        if ($prev === null) {
            return null;
        }
        if ($this->source() === 'proc') {
            $total = $read[1] - $prev[1];
            return $total > 0 ? self::clamp(($read[0] - $prev[0]) * 1000 / $total) : null;
        }
        $elapsedNs = $read[1] - $prev[1];
        $cores = $this->cores();
        if ($elapsedNs <= 0 || $cores <= 0) {
            return null;
        }
        return self::clamp(($read[0] - $prev[0]) * 1000 / ($elapsedNs * $cores));
    }

    /** @return array{0: float, 1: float}|null cgroups: [usage ns, now ns]; proc: [busy, total] jiffies */
    private function read(int $nowNs): ?array {
        switch ($this->source()) {
            case 'cgroup v2':
                $stat = @file_get_contents($this->cgroupRoot . '/cpu.stat');
                if ($stat === false || preg_match('/^usage_usec\s+(\d+)/m', $stat, $m) !== 1) {
                    return null;
                }
                return [(float)$m[1] * 1000, (float)$nowNs];
            case 'cgroup v1':
                $ns = $this->v1Usage();
                return $ns === null ? null : [$ns, (float)$nowNs];
            case 'proc':
                $fh = @fopen($this->procStat, 'r');
                $line = $fh === false ? false : fgets($fh);
                if ($fh !== false) {
                    fclose($fh);
                }
                if (!is_string($line) || !str_starts_with($line, 'cpu ')) {
                    return null;
                }
                $f = array_map('floatval', preg_split('/\s+/', trim(substr($line, 4))));
                $total = array_sum(array_slice($f, 0, 8));   // user..steal
                $idle = ($f[3] ?? 0) + ($f[4] ?? 0);           // idle + iowait
                return [$total - $idle, $total];
            default:
                return null;
        }
    }

    /** CPUs this pod may use. */
    public function cores(): float {
        if ($this->source() === 'cgroup v2') {
            $max = trim((string)@file_get_contents($this->cgroupRoot . '/cpu.max'));
            $parts = preg_split('/\s+/', $max);
            if (count($parts) === 2 && $parts[0] !== 'max' && (float)$parts[1] > 0) {
                return (float)$parts[0] / (float)$parts[1];
            }
        } elseif ($this->source() === 'cgroup v1') {
            foreach (['/cpu', '/cpu,cpuacct', ''] as $dir) {
                $q = @file_get_contents($this->cgroupRoot . $dir . '/cpu.cfs_quota_us');
                $p = @file_get_contents($this->cgroupRoot . $dir . '/cpu.cfs_period_us');
                if ($q !== false && $p !== false) {
                    if ((float)$q > 0 && (float)$p > 0) {
                        return (float)$q / (float)$p;
                    }
                    break;
                }
            }
        }
        return $this->hostCpus ?? (float)(function_exists('swoole_cpu_num') ? swoole_cpu_num() : 1);
    }

    private function v1Usage(): ?float {
        foreach (['/cpuacct', '/cpu,cpuacct', ''] as $dir) {
            $v = @file_get_contents($this->cgroupRoot . $dir . '/cpuacct.usage');
            if ($v !== false && is_numeric(trim($v))) {
                return (float)trim($v);
            }
        }
        return null;
    }

    private static function clamp(float $permille): int {
        return (int)max(0, min(1000, round($permille)));
    }
}
