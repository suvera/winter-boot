<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\resilience\StoreScope;

/**
 * Where rate-limit counters live (2.4+). acquire() must consume $cost
 * permits atomically, and must not count a denied request. A store that
 * cannot be reached throws: the limiter's onStoreFailure policy decides.
 */
interface RateLimitStore {
    public function acquire(RateLimitSpec $spec, string $hashedKey, int $cost): RateLimitDecision;

    public function scope(): StoreScope;

    public function supports(RateLimitAlgorithm $a): bool;
}
