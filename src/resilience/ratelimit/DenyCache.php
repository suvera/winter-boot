<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/**
 * Per-worker memory of "denied until" (2.4+), so a flood of a denied key
 * costs no store round trips. It only repeats denials the store already
 * made, never admits more. Capped: the oldest entry goes first.
 */
final class DenyCache {
    /** @var array<string, int> hashed key => denied until (ms) */
    private array $until = [];

    public function __construct(private readonly int $maxEntries = 10000) {
    }

    public function deniedFor(string $key, int $nowMs): int {
        $t = $this->until[$key] ?? 0;
        if ($t === 0) {
            return 0;
        }
        if ($t <= $nowMs) {
            unset($this->until[$key]);
            return 0;
        }
        return (int)ceil(($t - $nowMs) / 1000);
    }

    public function remember(string $key, int $untilMs): void {
        if ($this->maxEntries <= 0) {
            return;
        }
        unset($this->until[$key]);
        if (count($this->until) >= $this->maxEntries) {
            unset($this->until[array_key_first($this->until)]);
        }
        $this->until[$key] = $untilMs;
    }

    public function size(): int {
        return count($this->until);
    }
}
