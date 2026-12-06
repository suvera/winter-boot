<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/** The outcome of one acquire (2.4+). */
final class RateLimitDecision {
    public function __construct(
        public readonly bool $allowed,
        public readonly int $limit,
        public readonly int $remaining,
        public readonly int $resetSeconds,       // seconds until a permit is available again / the window rolls
        public readonly int $retryAfterSeconds,  // 0 when allowed, >= 1 when denied
        public readonly string $source,          // 'local' | 'redis' | 'pdo' | 'fallback-local' | 'allow' | 'deny-cache' | <bean>
    ) {
    }

    public function withSource(string $source): self {
        return new self($this->allowed, $this->limit, $this->remaining, $this->resetSeconds, $this->retryAfterSeconds, $source);
    }
}
