<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\Service;
use dev\winterframework\util\log\Wlf4p;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;
use dev\winterframework\exception\code\RetryError;

/**
 * Retry configuration of the application (2.4+): winter.resilience.retry.*,
 * the resolved policy and the fallbackMethod of every #[Retryable]
 * method (validated at boot by configure()), the discovered RetryListener
 * beans and the shared RetryExecutor.
 *
 * Per-worker singleton; it holds configuration and code-bounded caches
 * (keyed by method), never per-request state.
 */
#[Component]
final class RetryPolicyRegistry {
    use Wlf4p;

    public const PREFIX = 'winter.resilience.retry.';
    private const KEYS = ['maxAttempts', 'backoffMs', 'multiplier', 'maxBackoffMs', 'jitter', 'maxElapsedMs', 'retryOn'];
    private const BUILTIN = [
        'maxAttempts' => 3, 'backoffMs' => 200, 'multiplier' => 2.0, 'maxBackoffMs' => 5000,
        'jitter' => 0.1, 'maxElapsedMs' => 0, 'retryOn' => [],
    ];

    private bool $enabled = true;
    private int $maxAttemptsCap = 20;
    /** @var array<string, mixed> default.* values that are set */
    private array $defaults = [];
    /** @var string[] */
    private array $defaultNoRetryOn = [];
    /** @var array<string, array<string, mixed>> policy name => values that are set (+ noRetryOn) */
    private array $policies = [];
    /** @var string[] */
    private array $listenerClasses = [];
    /** @var RetryListener[]|null */
    private ?array $listeners = null;
    /** @var RetryListener[] */
    private array $added = [];
    /** @var array<string, RetryPolicy> */
    private array $resolved = [];
    /** @var array<string, ?ReflectionMethod> "Class::method" => fallback (null = none) */
    private array $recovers = [];
    private ?ApplicationContext $appCtx = null;
    private ?RetryExecutor $executor = null;

    private static ?self $fallback = null;

    public function __construct() {
    }

    /** The application's registry, or an unconfigured process default (tests without boot). */
    public static function of(?ApplicationContext $appCtx): self {
        try {
            if ($appCtx !== null && $appCtx->hasBeanByClass(self::class)) {
                $reg = $appCtx->beanByClass(self::class);
                if ($reg instanceof self) {
                    $reg->appCtx ??= $appCtx;
                    return $reg;
                }
            }
        } catch (Throwable) {
            // fall through to the defaults
        }
        self::$fallback ??= new self();
        self::$fallback->appCtx = $appCtx;
        return self::$fallback;
    }

    /** @internal tests only */
    public static function resetFallback(): void {
        self::$fallback = null;
    }

    /**
     * Reads winter.resilience.retry.*, finds RetryListener beans and
     * validates every #[Retryable] method (policy, values, fallbackMethod).
     *
     * @throws AnnotationException on any invalid setting
     */
    public function configure(ClassResources $resources, PropertyContext $props, ?ApplicationContext $appCtx = null): void {
        $this->appCtx = $appCtx ?? $this->appCtx;
        $this->enabled = (bool)$props->get(self::PREFIX . 'enabled', true);
        $this->maxAttemptsCap = (int)$props->get(self::PREFIX . 'maxAttemptsCap', 20);
        if ($this->maxAttemptsCap < 1) {
            throw new AnnotationException(self::PREFIX . 'maxAttemptsCap must be >= 1')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }

        $all = $props->getAll();
        $this->defaults = $this->readBlock($all, self::PREFIX . 'default.', 'default');
        $this->defaultNoRetryOn = $this->defaults['noRetryOn'] ?? [];
        unset($this->defaults['noRetryOn']);
        $this->policies = [];
        $prefix = self::PREFIX . 'policies.';
        foreach (array_keys($all) as $key) {
            if (str_starts_with((string)$key, $prefix)) {
                $rest = substr((string)$key, strlen($prefix));
                $name = explode('.', $rest, 2)[0];
                if ($name !== '' && !isset($this->policies[$name])) {
                    $this->policies[$name] = $this->readBlock($all, $prefix . $name . '.', 'policies.' . $name);
                }
            }
        }
        $this->resolved = [];
        $this->recovers = [];
        $this->listeners = null;

        $listeners = [];
        foreach ($resources as $class) {
            /** @var ClassResource $class */
            $name = $class->getClass()->getName();
            $isBean = $class->getAttribute(Component::class) !== null
                || $class->getAttribute(Service::class) !== null
                || $class->getAttribute(Configuration::class) !== null;
            if ($isBean && is_a($name, RetryListener::class, true)) {
                $listeners[] = $name;
            }
            foreach ($class->getMethods() as $method) {
                /** @var MethodResource $method */
                $stereo = $method->getAttribute(Retryable::class);
                if ($stereo instanceof Retryable) {
                    $ref = $method->getMethod()->getDelegate();
                    $key = $name . '::' . $ref->getName();
                    $this->resolve($stereo, $key);
                    $this->fallbackFor($name, $ref, $stereo);   // a missing or unfit fallback fails startup
                    RetryExecutor::pinMetricName($stereo->name !== '' ? $stereo->name : $key);
                }
            }
        }
        sort($listeners);
        $this->listenerClasses = $listeners;
    }

    public function isEnabled(): bool {
        return $this->enabled;
    }

    /**
     * The policy of a #[Retryable], resolved per key: attribute, then the
     * named policy, then default.*, then the built-in value; noRetryOn
     * lists are merged. Cached per method.
     *
     * @throws AnnotationException
     */
    public function resolve(Retryable $stereo, string $methodKey): RetryPolicy {
        if (isset($this->resolved[$methodKey])) {
            return $this->resolved[$methodKey];
        }
        if ($stereo->policy !== '' && !isset($this->policies[$stereo->policy])) {
            throw new AnnotationException('#[Retryable] on ' . $methodKey . ' names an unknown policy "'
                . $stereo->policy . '" (' . self::PREFIX . 'policies.' . $stereo->policy . ')')
                ->withWinterErrorCode(RetryError::UNKNOWN_POLICY);
        }
        $named = $stereo->policy !== '' ? $this->policies[$stereo->policy] : [];
        $v = [];
        foreach (self::KEYS as $k) {
            $v[$k] = $stereo->{$k} ?? $named[$k] ?? $this->defaults[$k] ?? self::BUILTIN[$k];
        }
        $noRetryOn = array_values(array_unique(array_merge(
            $stereo->noRetryOn ?? [], $named['noRetryOn'] ?? [], $this->defaultNoRetryOn)));
        try {
            Retryable::validateValues((int)$v['maxAttempts'], (int)$v['backoffMs'], (float)$v['multiplier'],
                (int)$v['maxBackoffMs'], (float)$v['jitter'], (int)$v['maxElapsedMs'], $this->maxAttemptsCap);
            $policy = new RetryPolicy(
                (int)$v['maxAttempts'],
                new ExponentialBackOff((int)$v['backoffMs'], (float)$v['multiplier'], (int)$v['maxBackoffMs'], (float)$v['jitter']),
                (int)$v['maxBackoffMs'],
                RetryPolicy::checkClasses($v['retryOn'], 'retryOn', true),
                RetryPolicy::checkClasses($noRetryOn, 'noRetryOn', false),
                (int)$v['maxElapsedMs']
            );
        } catch (InvalidArgumentException $e) {
            throw new AnnotationException('Invalid retry settings for ' . $methodKey . ': ' . $e->getMessage(), 0, $e)
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        return $this->resolved[$methodKey] = $policy;
    }

    /** The policy RetryTemplate uses when the caller passes none (default.* over built-ins). */
    public function defaultPolicy(): RetryPolicy {
        return $this->resolve(new Retryable(), "\0retryTemplate");
    }

    /**
     * @return array<string, ReflectionMethod>
     * @throws AnnotationException
     */
    /** The checked fallbackMethod of a #[Retryable] method on this bean class, or null (cached per method). */
    public function fallbackFor(string $beanClass, ReflectionMethod $retried, Retryable $stereo): ?ReflectionMethod {
        $key = $beanClass . '::' . $retried->getName();
        if (!array_key_exists($key, $this->recovers)) {
            $this->recovers[$key] = FallbackMethodResolver::resolve($beanClass, $retried, $stereo->fallbackMethod);
        }
        return $this->recovers[$key];
    }

    /** @return RetryListener[] discovered beans (resolved on first use) plus added ones */
    public function listeners(): array {
        if ($this->listeners === null) {
            $list = [];
            foreach ($this->listenerClasses as $cls) {
                try {
                    $bean = $this->appCtx?->beanByClass($cls);
                    if ($bean instanceof RetryListener) {
                        $list[] = $bean;
                    }
                } catch (Throwable $e) {
                    self::logWarning('RetryListener ' . $cls . ' could not be resolved: ' . $e::class);
                }
            }
            $this->listeners = $list;
        }
        return array_merge($this->listeners, $this->added);
    }

    /** Adds a listener for this worker (every #[Retryable] and the injected RetryTemplate). */
    public function addListener(RetryListener $l): void {
        $this->added[] = $l;
    }

    /** @return string[] */
    public function getListenerClasses(): array {
        return $this->listenerClasses;
    }

    public function executor(): RetryExecutor {
        return $this->executor ??= new RetryExecutor(null, function (): ?PrometheusMetricRegistry {
            $ctx = $this->appCtx;
            if ($ctx !== null && $ctx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                return $ctx->beanByClass(PrometheusMetricRegistry::class);
            }
            return null;
        });
    }

    /** @internal tests: swap the executor (e.g. with a recording sleeper) */
    public function setExecutor(RetryExecutor $executor): void {
        $this->executor = $executor;
    }

    /** @return array<string, mixed> the keys of one block that are set, typed and validated */
    private function readBlock(array $all, string $prefix, string $label): array {
        $out = [];
        $ints = ['maxAttempts', 'backoffMs', 'maxBackoffMs', 'maxElapsedMs'];
        $floats = ['multiplier', 'jitter'];
        foreach (array_merge($ints, $floats, ['retryOn', 'noRetryOn']) as $k) {
            if (!array_key_exists($prefix . $k, $all) || $all[$prefix . $k] === null) {
                continue;
            }
            $val = $all[$prefix . $k];
            if (in_array($k, $ints, true)) {
                if (!is_int($val) && !(is_string($val) && preg_match('/^-?\d{1,12}$/D', $val))) {
                    throw new AnnotationException(self::PREFIX . $label . '.' . $k . ' must be an integer')
                        ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
                }
                $val = (int)$val;
            } elseif (in_array($k, $floats, true)) {
                if (!is_numeric($val)) {
                    throw new AnnotationException(self::PREFIX . $label . '.' . $k . ' must be a number')
                        ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
                }
                $val = (float)$val;
            } else {
                if (!is_array($val)) {
                    throw new AnnotationException(self::PREFIX . $label . '.' . $k . ' must be a list of classes')
                        ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
                }
                try {
                    $val = RetryPolicy::checkClasses(array_values($val), self::PREFIX . $label . '.' . $k, $k === 'retryOn');
                } catch (InvalidArgumentException $e) {
                    throw new AnnotationException($e->getMessage(), 0, $e)
                        ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
                }
            }
            $out[$k] = $val;
        }
        try {
            Retryable::validateValues($out['maxAttempts'] ?? null, $out['backoffMs'] ?? null, $out['multiplier'] ?? null,
                $out['maxBackoffMs'] ?? null, $out['jitter'] ?? null, $out['maxElapsedMs'] ?? null, $this->maxAttemptsCap);
        } catch (InvalidArgumentException $e) {
            throw new AnnotationException(self::PREFIX . $label . ': ' . $e->getMessage(), 0, $e)
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
        return $out;
    }
}
