<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use Closure;
use dev\winterframework\resilience\support\FailureClassifier;
use Throwable;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\RetryError;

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
            throw new WinterInvalidArgumentException('maxAttempts must be >= 1')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($maxElapsedMs < 0) {
            throw new WinterInvalidArgumentException('maxElapsedMs must be >= 0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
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
                throw new WinterInvalidArgumentException($what . ' entries must be class names')
                    ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
            }
            $class = ltrim($class, '\\');
            if (!class_exists($class) && !interface_exists($class)) {
                throw new WinterInvalidArgumentException($what . ' names an unknown class ' . $class)
                    ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
            }
            if (!is_a($class, Throwable::class, true)) {
                throw new WinterInvalidArgumentException($what . ' entry ' . $class . ' is not a Throwable')
                    ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
            }
            if ($isRetryOn && FailureClassifier::isNeverOverridableClass($class)) {
                throw new WinterInvalidArgumentException($what . ' entry ' . $class
                    . ' can never be retried (\\Error and CancelledException are never retried)')
                    ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
            }
            $out[] = $class;
        }
        return $out;
    }
}
