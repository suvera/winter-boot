<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\resilience\ratelimit\store\FallbackRateLimitStore;
use dev\winterframework\util\Clock;

/**
 * One named limit (2.4+), shared by every method and caller that uses the
 * name. Keys are hashed before they reach a store or the deny cache.
 */
final class RateLimiter {
    /** @var callable(string, string): void|null limiter, outcome */
    private $onOutcome;

    public function __construct(
        private readonly RateLimitSpec $spec,
        private readonly string $storeName,
        private readonly ?RateLimitStore $store,
        private readonly ?FallbackRateLimitStore $fallback,
        private readonly string $policy,
        private readonly KeyHasher $hasher,
        private readonly ?DenyCache $denyCache,
        private readonly Clock $clock,
        ?callable $onOutcome = null,
    ) {
        $this->onOutcome = $onOutcome;
    }

    public function getSpec(): RateLimitSpec {
        return $this->spec;
    }

    public function getName(): string {
        return $this->spec->name;
    }

    public function getStoreName(): string {
        return $this->storeName;
    }

    public function getPolicy(): string {
        return $this->policy;
    }

    /** Programmatic use: $rawKey is hashed with source "key". */
    public function tryAcquire(string $rawKey, int $cost = 1): RateLimitDecision {
        return $this->acquireKey('key', $rawKey, $cost);
    }

    /** @throws RateLimitExceededException */
    public function acquireOrThrow(string $rawKey, int $cost = 1): RateLimitDecision {
        return $this->orThrow($this->acquireKey('key', $rawKey, $cost), 'key', []);
    }

    /** @throws RateLimitExceededException 503 under onStoreFailure: deny with the store down */
    public function acquireKey(string $source, string $raw, int $cost): RateLimitDecision {
        $hashed = $this->hasher->hash($this->spec->name, $source, $raw);
        $now = $this->clock->nowMs();
        if ($this->denyCache !== null) {
            $left = $this->denyCache->deniedFor($hashed, $now);
            if ($left > 0) {
                $this->outcome('denied');
                return new RateLimitDecision(false, $this->spec->limit, 0, $left, $left, 'deny-cache');
            }
        }
        try {
            $d = $this->fallback !== null
                ? $this->fallback->acquire($this->spec, $hashed, $cost, $this->policy, $source)
                : $this->store->acquire($this->spec, $hashed, $cost);
        } catch (RateLimitExceededException $e) {
            $this->outcome('store_error_denied');
            throw $e;
        }
        if (!$d->allowed && $this->denyCache !== null) {
            $this->denyCache->remember($hashed, $now + $d->retryAfterSeconds * 1000);
        }
        $this->outcome(match (true) {
            $d->source === 'allow' => 'store_error_allowed',
            $d->source === 'fallback-local' => $d->allowed ? 'fallback_local' : 'denied',
            default => $d->allowed ? 'allowed' : 'denied',
        });
        return $d;
    }

    /** @param array<string, string> $headers */
    public function orThrow(RateLimitDecision $d, string $source, array $headers): RateLimitDecision {
        if (!$d->allowed) {
            throw new RateLimitExceededException($this->spec->name, $d, $headers, $source);
        }
        return $d;
    }

    private function outcome(string $outcome): void {
        if ($this->onOutcome !== null) {
            ($this->onOutcome)($this->spec->name, $outcome);
        }
    }
}
