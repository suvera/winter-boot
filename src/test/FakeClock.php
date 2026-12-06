<?php
declare(strict_types=1);

namespace dev\winterframework\test;

use dev\winterframework\util\Clock;

/** A settable Clock for tests (README P7). */
final class FakeClock implements Clock {
    public function __construct(private int $nowMs = 0) {
    }

    public function nowMs(): int {
        return $this->nowMs;
    }

    public function setMs(int $nowMs): void {
        $this->nowMs = $nowMs;
    }

    public function setSeconds(float $seconds): void {
        $this->nowMs = (int)round($seconds * 1000);
    }

    public function advanceMs(int $ms): void {
        $this->nowMs += $ms;
    }
}
