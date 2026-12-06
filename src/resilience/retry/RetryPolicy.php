<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use Closure;
use dev\winterframework\resilience\support\FailureClassifier;
use Throwable;

/**
 * An immutable retry policy (2.4+). Build one with RetryPolicy::builder();
 * #[Retryable] policies are resolved by RetryPolicyRegistry.
 */
final class RetryPolicy {

    /**
     * @param string[] $retryOn
     * @param string[] $noRetryOn
     */
    public function __construct(
        private int $maxAttempts,
        private BackOff $backOff,
        private int $maxBackoffMs,
        private array $retryOn = [],
        private array $noRetryOn = [],
        private int $maxElapsedMs = 0,
        private ?Closure $retryIf = null
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be >= 1');
        }
        if ($maxElapsedMs < 0) {
            throw new \InvalidArgumentException('maxElapsedMs must be >= 0');
        }
    }

    public static function builder(): RetryPolicyBuilder {
        return new RetryPolicyBuilder();
    }

    public function maxAttempts(): int {
        return $this->maxAttempts;
    }

    public function backOff(): BackOff {
        return $this->backOff;
    }

    /** Upper bound of a single delay, also the cap of a remote Retry-After. */
    public function maxBackoffMs(): int {
        return $this->maxBackoffMs;
    }

    public function maxElapsedMs(): int {
        return $this->maxElapsedMs;
    }

    /** @return string[] */
    public function retryOn(): array {
        return $this->retryOn;
    }

    /** @return string[] */
    public function noRetryOn(): array {
        return $this->noRetryOn;
    }

    /**
     * Whether a failure may be retried (classification only; the attempt
     * count and the time budget are checked by RetryExecutor):
     * 1. \Error / CancelledException never; 2. noRetryOn; 3. the built-in
     * never-retry list unless named explicitly in retryOn; 4. retryOn
     * ([] = any \Exception), or the retryIf predicate instead.
     */
    public function shouldRetry(Throwable $t, int $attempt): bool {
        if (FailureClassifier::isNeverOverridable($t)) {
            return false;
        }
        foreach ($this->noRetryOn as $class) {
            if ($t instanceof $class) {
                return false;
            }
        }
        if (FailureClassifier::isNeverRetry($t, $this->retryOn)) {
            return false;
        }
        if ($this->retryIf !== null) {
            return (bool)($this->retryIf)($t, $attempt);
        }
        if ($this->retryOn === []) {
            return $t instanceof \Exception;
        }
        foreach ($this->retryOn as $class) {
            if ($t instanceof $class) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validates a list of Throwable classes for retryOn/noRetryOn.
     *
     * @param string[] $classes
     * @return string[] normalized (no leading backslash)
     */
    public static function checkClasses(array $classes, string $what, bool $isRetryOn): array {
        $out = [];
        foreach ($classes as $class) {
            if (!is_string($class)) {
                throw new \InvalidArgumentException($what . ' entries must be class names');
            }
            $class = ltrim($class, '\\');
            if (!class_exists($class) && !interface_exists($class)) {
                throw new \InvalidArgumentException($what . ' names an unknown class ' . $class);
            }
            if (!is_a($class, Throwable::class, true)) {
                throw new \InvalidArgumentException($what . ' entry ' . $class . ' is not a Throwable');
            }
            if ($isRetryOn && FailureClassifier::isNeverOverridableClass($class)) {
                throw new \InvalidArgumentException($what . ' entry ' . $class
                    . ' can never be retried (\\Error and CancelledException are never retried)');
            }
            $out[] = $class;
        }
        return $out;
    }
}
