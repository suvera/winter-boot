<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\stereotype;

use Attribute;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitAspect;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\exception\code\RetryError;

/**
 * At most `limit` concurrent executions per worker process (2.4+); order
 * -200. A call over the limit waits up to waitMs (0 = fail fast) and then
 * fails with ConcurrencyLimitExceededException (503). Methods sharing a
 * `name` share one permit pool and must declare the same limit.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class ConcurrencyLimit implements OrderedAopStereoType {
    use StereoTypeValidations;

    public const ORDER = -200;

    private static ?ConcurrencyLimitAspect $aspect = null;
    private string $methodKey = '';

    public function __construct(
        public int $limit = 0,           // > 0 required unless limitString is set
        public string $limitString = '', // '${my.limit}' property placeholder
        public int $waitMs = 0,          // 0 = fail fast; -1 = wait without limit; > 0 = wait up to
        public string $name = '',        // shared limiter name; '' = Class::method
    ) {
    }

    public function getOrder(): int {
        return self::ORDER;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return self::$aspect ??= new ConcurrencyLimitAspect();
    }

    /** The limiter name: `name`, or the declaring Class::method. */
    public function limiterName(): string {
        return $this->name !== '' ? $this->name : $this->methodKey;
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);
        $where = ReflectionUtil::getFqName($ref);
        $this->validateAopMethod($ref, 'ConcurrencyLimit');
        $this->methodKey = $ref->getDeclaringClass()->getName() . '::' . $ref->getName();

        if ($this->limitString === '' && $this->limit < 1) {
            throw new AnnotationException('#[ConcurrencyLimit] needs limit >= 1 or limitString at ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
        if ($this->limitString !== '' && !preg_match('/^\$\{[A-Za-z0-9_.\-]+}$/D', $this->limitString)) {
            throw new AnnotationException('#[ConcurrencyLimit] limitString must be a ${property} placeholder at ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
        if ($this->waitMs < -1) {
            throw new AnnotationException('#[ConcurrencyLimit] waitMs must be >= -1 at ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
        if ($this->name !== '' && !preg_match('/^[A-Za-z0-9_.:\-\\\\]{1,128}$/D', $this->name)) {
            throw new AnnotationException('#[ConcurrencyLimit] name must match [A-Za-z0-9_.:-]{1,128} at ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
    }
}
