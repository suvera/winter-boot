<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit\store;

use dev\winterframework\resilience\ratelimit\RateLimitDecision;
use dev\winterframework\resilience\ratelimit\RateLimitExceededException;
use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\ratelimit\RateLimitStore;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * Wraps a distributed store with the onStoreFailure policy (2.4+). A
 * thrown call, or one slower than slowMs, marks the store down in this
 * worker for 1 s; meanwhile checks go straight to the policy:
 *  - local: the same limit on this pod's table (degraded: the cluster
 *    limit becomes pods x limit while the store is down);
 *  - allow: fail open;
 *  - deny:  503 with Retry-After: 1 (WINTER-RATE-0002).
 * Failures are logged as one WARN per 30 s per worker, class only.
 */
final class FallbackRateLimitStore {
    use Wlf4p;

    public const POLICIES = ['local', 'allow', 'deny'];
    public const DOWN_MS = 1000;
    public const WARN_EVERY_MS = 30000;

    private int $downUntil = 0;
    private int $warnedAt = -self::WARN_EVERY_MS;
    /** @var callable(string, string): void|null limiter, policy */
    private $onFallback;

    public function __construct(
        private readonly RateLimitStore $primary,
        private readonly string $primaryName,
        private readonly LocalRateLimitStore $local,
        private readonly Clock $clock,
        private readonly int $slowMs = 50,
        ?callable $onFallback = null,
    ) {
        $this->onFallback = $onFallback;
    }

    public function getPrimary(): RateLimitStore {
        return $this->primary;
    }

    public function isDown(): bool {
        return $this->clock->nowMs() < $this->downUntil;
    }

    /** @throws RateLimitExceededException 503 under the deny policy */
    public function acquire(RateLimitSpec $spec, string $hashedKey, int $cost, string $policy, string $keySource): RateLimitDecision {
        $start = $this->clock->nowMs();
        if ($start >= $this->downUntil) {
            try {
                $d = $this->primary->acquire($spec, $hashedKey, $cost);
                $took = $this->clock->nowMs() - $start;
                if ($took > $this->slowMs) {
                    // The answer is still used; the next checks skip the slow store for a while.
                    $this->markDown($spec, $policy, 'slow call ' . $took . ' ms');
                }
                return $d;
            } catch (RateLimitExceededException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->markDown($spec, $policy, $e::class);
            }
        }
        if ($this->onFallback !== null) {
            ($this->onFallback)($spec->name, $policy);
        }
        return match ($policy) {
            'allow' => new RateLimitDecision(true, $spec->limit, $spec->limit, 1, 0, 'allow'),
            'deny' => throw RateLimitExceededException::storeUnavailable($spec->name, $keySource),
            default => $this->local->acquire($spec, $hashedKey, $cost)->withSource('fallback-local'),
        };
    }

    private function markDown(RateLimitSpec $spec, string $policy, string $why): void {
        $now = $this->clock->nowMs();
        $this->downUntil = $now + self::DOWN_MS;
        if ($now - $this->warnedAt >= self::WARN_EVERY_MS) {
            $this->warnedAt = $now;
            $what = match ($policy) {
                'allow' => 'allowed without a limit',
                'deny' => 'denied with 503',
                default => 'degraded to per-pod limits (cluster limit now pods x ' . $spec->limit . ')',
            };
            self::logWarning('Rate-limit store ' . $this->primaryName . ' unreachable (' . $why . '); limiter \''
                . $spec->name . '\' ' . $what);
        }
    }
}
