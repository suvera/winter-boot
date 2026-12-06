<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\shedding;

/**
 * One worker's recent throughput (2.4+, BBR as in Kratos): per bucket of
 * windowMs / buckets, how many requests completed and their total response
 * time. maxInFlight() is the concurrency the worker has shown it can serve:
 * the most passes of a bucket x the lowest bucket average response time, per
 * bucket time. Averages, not the single fastest call, so one 1 ms request
 * cannot pull the estimate down to 1. The bucket being filled is left out.
 * Plain arrays of fixed size: aggregate worker state, not request state.
 */
final class BbrWindow {
    /** @var int[] */
    private array $epoch;
    /** @var int[] */
    private array $pass;
    /** @var int[] */
    private array $rtSum;
    private int $bucketMs;

    public function __construct(private readonly int $windowSeconds = 10, private readonly int $buckets = 100) {
        $this->bucketMs = max(1, intdiv($windowSeconds * 1000, $buckets));
        $this->epoch = array_fill(0, $buckets, -1);
        $this->pass = array_fill(0, $buckets, 0);
        $this->rtSum = array_fill(0, $buckets, 0);
    }

    public function add(int $nowMs, int $rtMs): void {
        $b = intdiv($nowMs, $this->bucketMs);
        $i = $b % $this->buckets;
        if ($this->epoch[$i] !== $b) {
            $this->epoch[$i] = $b;
            $this->pass[$i] = 0;
            $this->rtSum[$i] = 0;
        }
        $this->pass[$i]++;
        $this->rtSum[$i] += max(1, $rtMs);
    }

    /** The in-flight count this worker can serve; null without completed buckets (never shed then). */
    public function maxInFlight(int $nowMs): ?int {
        $current = intdiv($nowMs, $this->bucketMs);
        $maxPass = 0;
        $minRt = PHP_FLOAT_MAX;
        for ($i = 0; $i < $this->buckets; $i++) {
            $e = $this->epoch[$i];
            if ($e < 0 || $e >= $current || $e <= $current - $this->buckets) {
                continue;
            }
            if ($this->pass[$i] === 0) {
                continue;
            }
            $maxPass = max($maxPass, $this->pass[$i]);
            $minRt = min($minRt, $this->rtSum[$i] / $this->pass[$i]);
        }
        if ($maxPass === 0) {
            return null;
        }
        return max(1, (int)ceil($maxPass * $minRt * $this->buckets / ($this->windowSeconds * 1000)));
    }
}
