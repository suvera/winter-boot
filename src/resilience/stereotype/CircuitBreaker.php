<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\stereotype;

use Attribute;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerAspect;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerMode;
use dev\winterframework\resilience\circuitbreaker\CircuitConfig;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\type\TypeAssert;
use Throwable;

/**
 * Stops calling a failing dependency for a while (2.4+). Put it on the
 * service method that calls the dependency. CLOSED: calls run and their
 * outcomes are counted over the last windowSeconds. When at least
 * minimumCalls ran and failureRateThreshold percent failed (or, with
 * slowCallMs, slowCallRateThreshold percent were slow), it goes OPEN:
 * calls are refused with CallNotPermittedException (503) for openSeconds.
 * Then HALF_OPEN lets halfOpenCalls trial calls through: it closes when
 * they went well, else opens again.
 *
 * The name is required; methods with the same name share one breaker (and
 * must declare the same settings). Order -400: inside #[Retryable] (-500),
 * so each retry attempt passes the breaker.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class CircuitBreaker implements OrderedAopStereoType {
    use StereoTypeValidations;

    public const ORDER = -400;

    private static ?CircuitBreakerAspect $aspect = null;

    /**
     * @param class-string[] $recordOn exceptions that count as failures; [] = every \Exception
     * @param class-string[] $ignoreOn exceptions that count as neither success nor failure
     */
    public function __construct(
        public string $name,
        public CircuitBreakerMode $mode = CircuitBreakerMode::THRESHOLD,
        public int $failureRateThreshold = 50,      // percent
        public int $slowCallRateThreshold = 100,    // percent; used only with slowCallMs
        public int $slowCallMs = 0,                 // 0 = slow calls are not tracked
        public int $slidingWindowSeconds = 60,      // 10 buckets
        public int $minimumCalls = 20,
        public int $openSeconds = 30,
        public int $halfOpenCalls = 5,
        public int $halfOpenMaxSeconds = 0,         // 0 = max(openSeconds, 2 x slowCallMs, 10 s)
        public float $adaptiveK = 1.5,              // ADAPTIVE only
        public array $recordOn = [],
        public array $ignoreOn = [],
        public string $fallbackMethod = '',         // a method of this bean, like #[Retryable(fallbackMethod)]
        public string $store = '',                  // '' = winter.resilience.circuitbreaker.store
    ) {
    }

    public function getOrder(): int {
        return self::ORDER;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return self::$aspect ??= new CircuitBreakerAspect();
    }

    public function toConfig(): CircuitConfig {
        return new CircuitConfig($this->name, $this->mode, $this->failureRateThreshold, $this->slowCallRateThreshold,
            $this->slowCallMs, $this->slidingWindowSeconds, $this->minimumCalls, $this->openSeconds,
            $this->halfOpenCalls, $this->halfOpenMaxSeconds, $this->adaptiveK,
            array_map(static fn($c) => ltrim((string)$c, '\\'), $this->recordOn),
            array_map(static fn($c) => ltrim((string)$c, '\\'), $this->ignoreOn));
    }

    public function init(object $ref): void {
        TypeAssert::typeOf($ref, RefMethod::class);
        $where = ReflectionUtil::getFqName($ref);
        $this->validateAopMethod($ref, 'CircuitBreaker');
        if ($ref->getDeclaringClass()->getAttributes(RestController::class) !== []) {
            throw self::invalid('#[CircuitBreaker] is not allowed on a RestController; put it on the service'
                . ' method that calls the dependency (' . $where . ')');
        }
        $ret = $ref->getReturnType();
        if ($ret instanceof \ReflectionNamedType
            && in_array(strtolower(ltrim($ret->getName(), '\\')), ['generator', 'iterator', 'iterable', 'traversable'], true)) {
            // A lazy body "succeeds" at once; its failures come later, outside the breaker.
            throw self::invalid('#[CircuitBreaker] cannot guard a lazy ' . $ret->getName()
                . ' body; return the values, or use CircuitBreakerRegistry::get() around the code that consumes it ('
                . $where . ')');
        }
        self::validate($this->toConfig(), $where);
        $declaring = $ref->getDeclaringClass();
        if (!$declaring->isAbstract() && !$declaring->isInterface() && !$declaring->isTrait()) {
            FallbackMethodResolver::resolve($declaring->getName(), $ref->getDelegate(), $this->fallbackMethod,
                'CircuitBreaker', RateError::INVALID_CIRCUIT_BREAKER);
        }
    }

    /** @throws AnnotationException */
    public static function validate(CircuitConfig $c, string $where): void {
        $bad = match (true) {
            trim($c->name) === '' || strlen($c->name) > 128 => 'name is required (at most 128 characters)',
            $c->failureRateThreshold < 1 || $c->failureRateThreshold > 100 => 'failureRateThreshold must be 1..100',
            $c->slowCallRateThreshold < 1 || $c->slowCallRateThreshold > 100 => 'slowCallRateThreshold must be 1..100',
            $c->slowCallMs < 0 => 'slowCallMs must be >= 0',
            $c->windowSeconds < 1 => 'slidingWindowSeconds must be >= 1',
            $c->minimumCalls < 1 => 'minimumCalls must be >= 1',
            $c->openSeconds < 1 => 'openSeconds must be >= 1',
            $c->halfOpenCalls < 1 => 'halfOpenCalls must be >= 1',
            $c->halfOpenMaxSeconds < 0 => 'halfOpenMaxSeconds must be >= 0',
            $c->adaptiveK < 1.0 => 'adaptiveK must be >= 1.0',
            default => null,
        };
        if ($bad === null) {
            foreach (['recordOn' => $c->recordOn, 'ignoreOn' => $c->ignoreOn] as $field => $list) {
                foreach ($list as $cls) {
                    if (!is_a($cls, Throwable::class, true)) {
                        $bad = $field . ' entry ' . $cls . ' is not a Throwable class';
                        break 2;
                    }
                }
            }
        }
        if ($bad !== null) {
            throw self::invalid('Invalid #[CircuitBreaker] at ' . $where . ': ' . $bad);
        }
    }

    public static function invalid(string $message): AnnotationException {
        return new AnnotationException($message)->withWinterErrorCode(RateError::INVALID_CIRCUIT_BREAKER);
    }
}
