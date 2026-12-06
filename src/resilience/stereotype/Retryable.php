<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\stereotype;

use Attribute;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\resilience\retry\RetryAspect;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\type\TypeAssert;
use InvalidArgumentException;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;

/**
 * Retries a bean method with backoff (2.4+). Order -500: it wraps the
 * circuit breaker, rate limit, concurrency limit, validation,
 * transactions, locks and caching, so each attempt runs them anew.
 *
 * Tuning parameters are nullable: null = not set, resolved per key from
 * the attribute, then winter.resilience.retry.policies.<policy>, then
 * winter.resilience.retry.default, then the built-in value shown.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Retryable implements OrderedAopStereoType {
    use StereoTypeValidations;

    public const ORDER = -500;

    private static ?RetryAspect $aspect = null;

    public function __construct(
        public ?int $maxAttempts = null,      // => 3; includes the first call; 1 = no retry
        public ?int $backoffMs = null,        // => 200; delay before the 2nd attempt
        public ?float $multiplier = null,     // => 2.0
        public ?int $maxBackoffMs = null,     // => 5000; cap per delay
        public ?float $jitter = null,         // => 0.1; +/- fraction of each delay
        public ?array $retryOn = null,        // => []; [] = any \Exception
        public ?array $noRetryOn = null,      // => []; wins over retryOn
        public ?int $maxElapsedMs = null,     // => 0; total budget incl. sleeps; 0 = unlimited
        public string $policy = '',           // winter.resilience.retry.policies.<name>
        public string $fallbackMethod = '',   // method of this bean run when retries end; '' = none
        public string $name = '',             // metrics/log label; '' = Class::method
    ) {
    }

    public function getOrder(): int {
        return self::ORDER;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return self::$aspect ??= new RetryAspect();
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);
        $where = ReflectionUtil::getFqName($ref);
        $this->validateAopMethod($ref, 'Retryable');

        if ($ref->getDeclaringClass()->getAttributes(RestController::class) !== []) {
            throw new AnnotationException('#[Retryable] is not allowed on a RestController; move the retried'
                . ' logic into a #[Service] (' . $where . ')')
                ->withWinterErrorCode(RetryError::RETRYABLE_NOT_ALLOWED);
        }
        foreach ($ref->getParameters() as $param) {
            if ($param->isPassedByReference()) {
                throw new AnnotationException('#[Retryable] cannot retry a method with a by-reference parameter ($'
                    . $param->getName() . ') at ' . $where)
                    ->withWinterErrorCode(RetryError::RETRYABLE_NOT_ALLOWED);
            }
        }
        $ret = $ref->getReturnType();
        if ($ret instanceof \ReflectionNamedType
            && in_array(strtolower(ltrim($ret->getName(), '\\')), ['generator', 'iterator', 'iterable', 'traversable'], true)) {
            throw new AnnotationException('#[Retryable] cannot retry a lazy ' . $ret->getName()
                . ' body; use RetryTemplate around the code that consumes it (' . $where . ')')
                ->withWinterErrorCode(RetryError::RETRYABLE_NOT_ALLOWED);
        }
        try {
            self::validateValues($this->maxAttempts, $this->backoffMs, $this->multiplier, $this->maxBackoffMs,
                $this->jitter, $this->maxElapsedMs);
            RetryPolicy::checkClasses($this->retryOn ?? [], 'retryOn', true);
            RetryPolicy::checkClasses($this->noRetryOn ?? [], 'noRetryOn', false);
        } catch (InvalidArgumentException $e) {
            throw new AnnotationException('Invalid #[Retryable] at ' . $where . ': ' . $e->getMessage(), 0, $e)
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        // Checked when the class is scanned, so a missing or unfit fallback stops
        // startup. An abstract class may leave it to its subclasses; the bean
        // class is checked again at startup (RetryPolicyRegistry::configure()).
        $declaring = $ref->getDeclaringClass();
        if (!$declaring->isAbstract() && !$declaring->isInterface() && !$declaring->isTrait()) {
            FallbackMethodResolver::resolve($declaring->getName(), $ref->getDelegate(), $this->fallbackMethod);
        }
    }

    /** Range checks on the values that are set (null = not set). */
    public static function validateValues(
        ?int $maxAttempts,
        ?int $backoffMs,
        ?float $multiplier,
        ?int $maxBackoffMs,
        ?float $jitter,
        ?int $maxElapsedMs,
        int $maxAttemptsCap = PHP_INT_MAX
    ): void {
        if ($maxAttempts !== null && ($maxAttempts < 1 || $maxAttempts > $maxAttemptsCap)) {
            throw new WinterInvalidArgumentException('maxAttempts must be between 1 and ' . $maxAttemptsCap)
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($backoffMs !== null && $backoffMs < 0) {
            throw new WinterInvalidArgumentException('backoffMs must be >= 0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($multiplier !== null && $multiplier < 1.0) {
            throw new WinterInvalidArgumentException('multiplier must be >= 1.0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($maxBackoffMs !== null && ($maxBackoffMs < 0 || ($backoffMs !== null && $maxBackoffMs < $backoffMs))) {
            throw new WinterInvalidArgumentException('maxBackoffMs must be >= backoffMs')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($jitter !== null && ($jitter < 0.0 || $jitter > 1.0)) {
            throw new WinterInvalidArgumentException('jitter must be between 0.0 and 1.0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        if ($maxElapsedMs !== null && $maxElapsedMs < 0) {
            throw new WinterInvalidArgumentException('maxElapsedMs must be >= 0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
    }
}
