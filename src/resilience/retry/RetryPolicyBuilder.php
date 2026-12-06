<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use Closure;

final class RetryPolicyBuilder {
    private int $maxAttempts = 3;
    private ?BackOff $backOff = null;
    private int $maxBackoffMs = 5000;
    private array $retryOn = [];
    private array $noRetryOn = [];
    private int $maxElapsedMs = 0;
    private ?Closure $retryIf = null;

    public function maxAttempts(int $n): self {
        $this->maxAttempts = $n;
        return $this;
    }

    public function backoff(int $initialMs, float $multiplier = 2.0, int $maxMs = 5000, float $jitter = 0.1): self {
        $this->backOff = new ExponentialBackOff($initialMs, $multiplier, $maxMs, $jitter);
        $this->maxBackoffMs = $maxMs;
        return $this;
    }

    public function fixedBackoff(int $ms): self {
        $this->backOff = new FixedBackOff($ms);
        $this->maxBackoffMs = $ms;
        return $this;
    }

    public function retryOn(string ...$throwableClasses): self {
        $this->retryOn = RetryPolicy::checkClasses($throwableClasses, 'retryOn', true);
        return $this;
    }

    public function noRetryOn(string ...$throwableClasses): self {
        $this->noRetryOn = RetryPolicy::checkClasses($throwableClasses, 'noRetryOn', false);
        return $this;
    }

    /** fn(Throwable $t, int $attempt): bool, replacing retryOn (the never-retry rules still apply first). */
    public function retryIf(Closure $predicate): self {
        $this->retryIf = $predicate;
        return $this;
    }

    public function maxElapsedMs(int $ms): self {
        $this->maxElapsedMs = $ms;
        return $this;
    }

    public function build(): RetryPolicy {
        return new RetryPolicy(
            $this->maxAttempts,
            $this->backOff ?? new ExponentialBackOff(200, 2.0, 5000, 0.1),
            $this->maxBackoffMs,
            $this->retryOn,
            $this->noRetryOn,
            $this->maxElapsedMs,
            $this->retryIf
        );
    }
}
