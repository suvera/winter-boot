<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

/**
 * The settings of one breaker after the yml overrides, checked at startup.
 * The window has 10 buckets of windowSeconds/10 each.
 */
final readonly class CircuitConfig {
    public const BUCKETS = 10;

    /**
     * @param class-string[] $recordOn
     * @param class-string[] $ignoreOn
     */
    public function __construct(
        public string $name,
        public CircuitBreakerMode $mode = CircuitBreakerMode::THRESHOLD,
        public int $failureRateThreshold = 50,
        public int $slowCallRateThreshold = 100,
        public int $slowCallMs = 0,
        public int $windowSeconds = 60,
        public int $minimumCalls = 20,
        public int $openSeconds = 30,
        public int $halfOpenCalls = 5,
        public int $halfOpenMaxSeconds = 0,
        public float $adaptiveK = 1.5,
        public array $recordOn = [],
        public array $ignoreOn = [],
    ) {
    }

    public function bucketMs(): int {
        return intdiv($this->windowSeconds * 1000, self::BUCKETS);
    }

    /** How long HALF_OPEN may wait for its trials before it opens again. */
    public function halfOpenDeadlineMs(): int {
        $s = $this->halfOpenMaxSeconds > 0 ? $this->halfOpenMaxSeconds
            : max($this->openSeconds, (int)ceil(2 * $this->slowCallMs / 1000), 10);
        return $s * 1000;
    }

    /** Same settings (a name shared by several methods must mean one breaker). */
    public function sameAs(self $o): bool {
        return $this == $o;
    }

    public function describe(): string {
        return $this->mode === CircuitBreakerMode::ADAPTIVE
            ? 'adaptive K=' . $this->adaptiveK . ' over ' . $this->windowSeconds . ' s'
            : 'failures >= ' . $this->failureRateThreshold . '% of >= ' . $this->minimumCalls . ' calls in '
            . $this->windowSeconds . ' s' . ($this->slowCallMs > 0 ? ', slow >= ' . $this->slowCallMs . ' ms' : '')
            . ', open ' . $this->openSeconds . ' s';
    }
}
