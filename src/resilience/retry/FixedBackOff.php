<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

final class FixedBackOff implements BackOff {
    public function __construct(public readonly int $ms) {
        if ($ms < 0) {
            throw new \InvalidArgumentException('Backoff must be >= 0 ms');
        }
    }

    public function delayMs(int $attempt): int {
        return $this->ms;
    }
}
