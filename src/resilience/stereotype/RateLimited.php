<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\stereotype;

use Attribute;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\resilience\ratelimit\KeySource;
use dev\winterframework\resilience\ratelimit\RateLimitAlgorithm;
use dev\winterframework\resilience\ratelimit\RateLimitedAspect;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\util\NamedComponent;
use dev\winterframework\type\TypeAssert;

/**
 * Limits how often a method may be called per key (2.4+); order -300.
 * On a controller endpoint the limit runs once in the dispatcher, after
 * the app's preHandle() interceptors and before the body is parsed, and
 * answers 429 with Retry-After. On a service method it is an aspect that
 * throws RateLimitExceededException. Repeatable: every limit must allow
 * the call; the first one that refuses stops the check, so later limits
 * are not charged for a refused call. Repeated limits need distinct names.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RateLimited implements OrderedAopStereoType {
    use StereoTypeValidations;
    use NamedComponent;

    public const ORDER = -300;
    public const NAME_PATTERN = '/^[A-Za-z0-9_.:\-\\\\]{1,128}$/D';

    private static ?RateLimitedAspect $aspect = null;
    private string $methodKey = '';
    private bool $onController = false;

    public function __construct(
        public string $name = '',                  // limiter name; '' = Class::method. Shared across methods if equal.
        public int $limit = 0,                     // permits per window (> 0 unless winter.resilience.ratelimit.limits.<name>)
        public int $windowSeconds = 60,
        public int $burst = 0,                     // TOKEN_BUCKET capacity; 0 = limit
        public RateLimitAlgorithm $algorithm = RateLimitAlgorithm::SLIDING_WINDOW,
        public KeySource $key = KeySource::IP,
        public string $keyHeader = '',             // KeySource::HEADER
        public string $keyExpression = '',         // KeySource::ARGUMENT: '#{tenantId}'
        public string $keyResolver = '',           // KeySource::CUSTOM: bean name or class implementing RateLimitKeyResolver
        public int $cost = 1,
        public string $store = '',                 // '' = winter.resilience.ratelimit.store; local|redis|<bean name>
        public string $onStoreFailure = '',        // '' = winter.resilience.ratelimit.onStoreFailure; local|allow|deny
        public bool $headers = true,               // RateLimit / RateLimit-Policy on controller responses
        public string $onNoRequest = 'error',      // IP/HEADER/PRINCIPAL with no current request: error | global
    ) {
    }

    public function getOrder(): int {
        return self::ORDER;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return self::$aspect ??= new RateLimitedAspect();
    }

    /** The limiter name: `name`, or the declaring Class::method. */
    public function limiterName(): string {
        return $this->name !== '' ? $this->name : $this->methodKey;
    }

    public function isOnController(): bool {
        return $this->onController;
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);
        $where = ReflectionUtil::getFqName($ref);
        $this->validateAopMethod($ref, 'RateLimited');
        $this->methodKey = $ref->getDeclaringClass()->getName() . '::' . $ref->getName();
        $this->onController = $ref->getDeclaringClass()->getAttributes(RestController::class) !== [];
        $this->initNameObject($this->keyExpression);
        self::validate($this, $where);
    }

    /** @throws AnnotationException WINTER-RATE-0006 */
    public static function validate(RateLimited $a, string $where): void {
        $fail = static fn(string $m) => new AnnotationException('#[RateLimited] ' . $m . ' at ' . $where)
            ->withWinterErrorCode(RateError::INVALID_RATE_LIMIT);
        if ($a->name !== '' && !preg_match(self::NAME_PATTERN, $a->name)) {
            throw $fail('name must match [A-Za-z0-9_.:-]{1,128}');
        }
        if ($a->limit < 0 || ($a->limit === 0 && $a->name === '')) {
            throw $fail('needs limit >= 1 (or a name configured in winter.resilience.ratelimit.limits)');
        }
        if ($a->windowSeconds < 1) {
            throw $fail('windowSeconds must be >= 1');
        }
        if ($a->burst < 0 || $a->cost < 1) {
            throw $fail('needs burst >= 0 and cost >= 1');
        }
        if ($a->limit > 0 && $a->cost > max($a->limit, $a->burst)) {
            throw $fail('cost ' . $a->cost . ' is larger than the limit');
        }
        if ($a->key === KeySource::HEADER && trim($a->keyHeader) === '') {
            throw $fail('key: HEADER needs keyHeader');
        }
        if ($a->key === KeySource::ARGUMENT) {
            if ($a->keyExpression === '') {
                throw $fail('key: ARGUMENT needs keyExpression, e.g. \'#{tenantId}\'');
            }
            if ($a->onController) {
                throw $fail('key: ARGUMENT is not allowed on a controller (limits run before arguments are bound); use HEADER or CUSTOM');
            }
        }
        if ($a->key === KeySource::CUSTOM && $a->keyResolver === '') {
            throw $fail('key: CUSTOM needs keyResolver');
        }
        if (!in_array($a->onStoreFailure, ['', 'local', 'allow', 'deny'], true)) {
            throw $fail('onStoreFailure must be local, allow or deny');
        }
        if (!in_array($a->onNoRequest, ['error', 'global'], true)) {
            throw $fail('onNoRequest must be error or global');
        }
    }
}
