<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

/**
 * What a store knows about one breaker at one moment. $published is false
 * while the details for $version are not written yet; readers then take the
 * safe reading (OPEN stays open, HALF_OPEN hands out no trial).
 */
final readonly class CircuitSnapshot {
    public function __construct(
        public CircuitState $state,
        public int $version,
        public bool $published,
        public int $openedAtMs,
        public int $calls = 0,
        public int $failures = 0,
        public int $slow = 0,
        public int $rejected = 0,
        public int $trialDone = 0,
        public int $trialFailures = 0,
        public int $trialSlow = 0,
        public int $trialLeft = 0,
    ) {
    }

    /** HALF_OPEN trials handed out that have not reported back yet. */
    public function trialsOutstanding(int $halfOpenCalls): int {
        return max(0, $halfOpenCalls - max(0, $this->trialLeft) - $this->trialDone);
    }

    public function failureRate(): float {
        return $this->calls > 0 ? $this->failures * 100 / $this->calls : 0.0;
    }

    public function slowRate(): float {
        return $this->calls > 0 ? $this->slow * 100 / $this->calls : 0.0;
    }
}
