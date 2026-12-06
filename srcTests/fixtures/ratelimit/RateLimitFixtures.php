<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\RateLimit;

use dev\winterframework\resilience\ratelimit\RateLimitAlgorithm;
use dev\winterframework\resilience\ratelimit\RateLimitDecision;
use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\ratelimit\RateLimitStore;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\resilience\StoreScope;
use dev\winterframework\util\Clock;

/** A distributed store stand-in: can fail, deny or be slow. */
final class FakeClusterStore implements RateLimitStore {
    public bool $fail = false;
    public bool $deny = false;
    public int $delayMs = 0;
    public int $calls = 0;
    public ?Clock $clock = null;

    public function acquire(RateLimitSpec $spec, string $hashedKey, int $cost): RateLimitDecision {
        $this->calls++;
        if ($this->clock !== null && $this->delayMs > 0 && property_exists($this->clock, 'ms')) {
            $this->clock->ms += $this->delayMs;
        }
        if ($this->fail) {
            throw new \RuntimeException('connection refused');
        }
        return $this->deny ? new RateLimitDecision(false, $spec->limit, 0, 30, 30, 'fake')
            : new RateLimitDecision(true, $spec->limit, $spec->limit - 1, 30, 0, 'fake');
    }

    public function scope(): StoreScope {
        return StoreScope::CLUSTER;
    }

    public function supports(RateLimitAlgorithm $a): bool {
        return true;
    }
}

class RateLimitConflictFixture {
    #[RateLimited(name: 'shared', limit: 5)]
    public function a(): void {
    }

    #[RateLimited(name: 'shared', limit: 6)]
    public function b(): void {
    }
}

class RateLimitRepeatedUnnamedFixture {
    #[RateLimited(limit: 5)]
    #[RateLimited(name: 'x', limit: 6)]
    public function a(): void {
    }
}

class RateLimitPrincipalFixture {
    #[RateLimited(name: 'p', limit: 1, key: \dev\winterframework\resilience\ratelimit\KeySource::PRINCIPAL)]
    public function a(): void {
    }
}

#[\dev\winterframework\stereotype\RestController]
class RateLimitArgumentController {
    #[\dev\winterframework\stereotype\web\GetMapping(path: '/arg/{id}')]
    #[RateLimited(name: 'arg', limit: 1, key: \dev\winterframework\resilience\ratelimit\KeySource::ARGUMENT, keyExpression: '#{id}')]
    public function byId(#[\dev\winterframework\stereotype\web\PathVariable] string $id): void {
    }
}

#[\dev\winterframework\stereotype\RestController]
class RateLimitHelperController {
    #[RateLimited(name: 'helper', limit: 1)]
    public function helper(): void {
    }
}
