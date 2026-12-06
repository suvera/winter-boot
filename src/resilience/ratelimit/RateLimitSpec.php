<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/** An immutable limit (2.4+), built at boot. */
final class RateLimitSpec {
    public function __construct(
        public readonly string $name,
        public readonly int $limit,
        public readonly int $windowSeconds,
        public readonly int $burst = 0,
        public readonly RateLimitAlgorithm $algorithm = RateLimitAlgorithm::SLIDING_WINDOW,
    ) {
    }

    public function capacity(): int {
        return $this->burst > 0 ? $this->burst : $this->limit;
    }

    public function sameAs(RateLimitSpec $o): bool {
        return $this->limit === $o->limit && $this->windowSeconds === $o->windowSeconds
            && $this->capacity() === $o->capacity() && $this->algorithm === $o->algorithm;
    }

    public function describe(): string {
        return $this->limit . '/' . $this->windowSeconds . 's ' . $this->algorithm->value
            . ($this->burst > 0 ? ' burst ' . $this->burst : '');
    }
}
