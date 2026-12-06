<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/**
 * Pure rate-limit arithmetic (2.4+), shared by the stores and tested
 * without a clock or a store.
 */
final class RateLimitMath {
    private function __construct() {
    }

    /** Window index of $nowMs. */
    public static function window(int $nowMs, int $windowMs): int {
        return intdiv($nowMs, $windowMs);
    }

    /**
     * Sliding window counter (Cloudflare style). $currAfter already holds
     * this request's cost; on deny the caller takes it back.
     *
     * @return array{0: bool, 1: int, 2: int, 3: int} allowed, remaining, resetSeconds, retryAfterSeconds
     */
    public static function slidingWindow(int $limit, int $windowMs, int $nowMs, int $prev, int $currAfter, int $cost): array {
        $elapsed = $nowMs - self::window($nowMs, $windowMs) * $windowMs;
        $weight = 1.0 - $elapsed / $windowMs;
        $estimate = $prev * $weight + $currAfter;
        $reset = max(1, (int)ceil(($windowMs - $elapsed) / 1000));
        if ($estimate <= $limit) {
            return [true, max(0, (int)floor($limit - $estimate)), $reset, 0];
        }
        $before = $estimate - $cost;   // the request is not counted
        $currBefore = $currAfter - $cost;
        if ($currBefore + $cost > $limit || $prev <= 0) {
            // The current window alone is over: wait for it to roll.
            $retry = (int)ceil(($windowMs - $elapsed) / 1000);
        } else {
            // The previous window's weight must decay by (before + cost - limit).
            $perMs = $prev / $windowMs;
            $retry = (int)ceil(($before + $cost - $limit) / $perMs / 1000);
            $retry = min($retry, (int)ceil($windowMs / 1000));
        }
        return [false, max(0, (int)floor($limit - $before)), $reset, max(1, $retry)];
    }

    /**
     * Token bucket refill and take.
     *
     * @return array{0: bool, 1: float, 2: int} allowed, tokens left, retryAfterSeconds
     */
    public static function tokenBucket(int $capacity, int $limit, int $windowMs, float $tokens, int $tsMs, int $nowMs, int $cost): array {
        $ratePerMs = $limit / $windowMs;
        $tokens = min((float)$capacity, $tokens + max(0, $nowMs - $tsMs) * $ratePerMs);
        if ($tokens >= $cost) {
            return [true, $tokens - $cost, 0];
        }
        return [false, $tokens, max(1, (int)ceil(($cost - $tokens) / $ratePerMs / 1000))];
    }
}
