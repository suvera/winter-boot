<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\resilience\StoreScope;
use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SystemClock;
use ReflectionMethod;
use Throwable;

/**
 * Every circuit breaker of the app (2.4+). At startup, in the master:
 *  - configure(): reads each #[CircuitBreaker] and the
 *    winter.resilience.circuitbreaker.* settings, and checks them (a bad
 *    setting, a breaker on a controller, an unfit fallback, a name declared
 *    twice with different settings or more than maxBreakers stop startup);
 *  - finish(): creates the store (a store must be chosen; this release has
 *    "local", one state per pod) before the workers fork.
 * Names are fixed at startup: get() of another name throws.
 */
#[Component]
final class CircuitBreakerRegistry {
    use Wlf4p;

    public const PREFIX = 'winter.resilience.circuitbreaker.';
    public const METRIC_CALLS = 'circuitbreaker_calls';
    public const METRIC_TRANSITIONS = 'circuitbreaker_transitions';
    private const FIELDS = ['mode' => 'string', 'failureRateThreshold' => 'int', 'slowCallRateThreshold' => 'int',
        'slowCallMs' => 'int', 'slidingWindowSeconds' => 'int', 'minimumCalls' => 'int', 'openSeconds' => 'int',
        'halfOpenCalls' => 'int', 'halfOpenMaxSeconds' => 'int', 'adaptiveK' => 'float'];

    /** @var array<string, array{config: CircuitConfig, store: string, where: string}> */
    private array $declared = [];
    /** @var array<string, CircuitBreakerHandle> */
    private array $handles = [];
    /** @var array<string, array<string, mixed>> */
    private array $overrides = [];
    /** @var array<string, ?ReflectionMethod> bean::method => fallback (bounded by code) */
    private array $fallbacks = [];
    private string $defaultStore = '';
    private int $maxBreakers = 256;
    private ?LocalCircuitStateStore $local = null;
    private ?ApplicationContext $appCtx = null;
    private Clock $clock;

    public function __construct() {
        $this->clock = new SystemClock();
    }

    public static function of(?ApplicationContext $appCtx): ?self {
        try {
            if ($appCtx !== null && $appCtx->hasBeanByClass(self::class)) {
                $reg = $appCtx->beanByClass(self::class);
                return $reg instanceof self ? $reg : null;
            }
        } catch (Throwable) {
            // not available
        }
        return null;
    }

    /** @internal tests */
    public function setClock(Clock $clock): void {
        $this->clock = $clock;
    }

    /** @throws AnnotationException */
    public function configure(ClassResources $resources, PropertyContext $props): void {
        $p = self::PREFIX;
        $this->defaultStore = trim((string)$props->get($p . 'store', ''));
        $this->maxBreakers = (int)$props->get($p . 'maxBreakers', 256);
        if ($this->maxBreakers < 1) {
            throw CircuitBreaker::invalid($p . 'maxBreakers must be >= 1');
        }
        $this->readOverrides($props);

        foreach ($resources as $class) {
            /** @var ClassResource $class */
            $ref = $class->getClass();
            if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait()) {
                continue;   // checked on each bean subclass
            }
            $beanClass = $ref->getName();
            foreach ($class->getMethods() as $method) {
                /** @var MethodResource $method */
                $stereo = $method->getAttribute(CircuitBreaker::class);
                if (!$stereo instanceof CircuitBreaker) {
                    continue;
                }
                $m = $method->getMethod()->getDelegate();
                $where = $beanClass . '::' . $m->getName() . '()';
                if ($ref->getAttributes(RestController::class) !== []) {
                    throw CircuitBreaker::invalid('#[CircuitBreaker] is not allowed on a RestController; put it on the'
                        . ' service method that calls the dependency (' . $where . ')');
                }
                $this->declare($stereo->toConfig(), $stereo->store, $where);
                $this->fallbackFor($beanClass, $m, $stereo);   // a missing or unfit fallback stops startup
            }
        }
        // Breakers named only in yml, for CircuitBreakerRegistry::get() in code.
        foreach (array_keys($this->overrides) as $name) {
            if (!isset($this->declared[$name])) {
                $this->declare(new CircuitConfig((string)$name), '', $p . 'instances.' . $name);
            }
        }
        if (count($this->declared) > $this->maxBreakers) {
            throw CircuitBreaker::invalid(count($this->declared) . ' circuit breakers are declared, more than '
                . $p . 'maxBreakers (' . $this->maxBreakers . ')');
        }
    }

    /**
     * Creates the store and the breakers (startup, master, before fork).
     *
     * @throws AnnotationException
     */
    public function finish(ApplicationContext $appCtx): void {
        $this->appCtx = $appCtx;
        if ($this->declared === []) {
            return;
        }
        foreach ($this->declared as $name => $d) {
            $store = $d['store'];
            if ($store === '') {
                throw new AnnotationException('Circuit breaker \'' . $name . '\' has no store: choose '
                    . self::PREFIX . 'store: local (one state per pod)')
                    ->withWinterErrorCode(RateError::STORE_NOT_CONFIGURED);
            }
            if ($store !== 'local') {
                throw new AnnotationException('Circuit breaker \'' . $name . '\': store ' . $store
                    . ' is not available in this release; use local (one state per pod)')
                    ->withWinterErrorCode(RateError::STORE_NOT_CONFIGURED);
            }
        }
        $this->local = new LocalCircuitStateStore($this->maxBreakers);
        $summary = [];
        foreach ($this->declared as $name => $d) {
            $this->local->register($d['config']);
            $this->handles[$name] = $this->newHandle($d['config'], $this->local);
            $summary[] = $name . ' (' . $d['config']->describe() . ', store local, this pod only)';
        }
        self::logInfo('Circuit breakers: ' . implode('; ', $summary));
    }

    public function isActive(): bool {
        return $this->handles !== [];
    }

    /** @throws CircuitBreakerException for a name not declared at startup */
    public function get(string $name): CircuitBreakerHandle {
        return $this->handles[$name] ?? throw new CircuitBreakerException('No circuit breaker \'' . $name
            . '\' was declared at startup (#[CircuitBreaker] or ' . self::PREFIX . 'instances)');
    }

    /** @return array<string, CircuitBreakerHandle> */
    public function all(): array {
        return $this->handles;
    }

    public function scopeOf(string $name): StoreScope {
        return isset($this->handles[$name]) ? $this->handles[$name]->getStore()->scope() : StoreScope::POD;
    }

    /** The checked fallback of $method on $beanClass, or null (cached; bounded by code). */
    public function fallbackFor(string $beanClass, ReflectionMethod $method, CircuitBreaker $stereo): ?ReflectionMethod {
        $key = $beanClass . '::' . $method->getName();
        if (!array_key_exists($key, $this->fallbacks)) {
            $this->fallbacks[$key] = FallbackMethodResolver::resolve($beanClass, $method, $stereo->fallbackMethod,
                'CircuitBreaker', RateError::INVALID_CIRCUIT_BREAKER);
        }
        return $this->fallbacks[$key];
    }

    /** @throws AnnotationException */
    private function declare(CircuitConfig $config, string $store, string $where): void {
        $config = $this->withOverride($config);
        CircuitBreaker::validate($config, $where);
        $store = $this->overrides[$config->name]['store'] ?? ($store !== '' ? $store : $this->defaultStore);
        if (isset($this->declared[$config->name])) {
            $d = $this->declared[$config->name];
            if (!$d['config']->sameAs($config) || $d['store'] !== $store) {
                throw CircuitBreaker::invalid('circuit breaker \'' . $config->name . '\' is declared with different'
                    . ' settings at ' . $d['where'] . ' and ' . $where . '; methods sharing a name share one breaker');
            }
            return;
        }
        $this->declared[$config->name] = ['config' => $config, 'store' => $store, 'where' => $where];
    }

    private function withOverride(CircuitConfig $c): CircuitConfig {
        $o = $this->overrides[$c->name] ?? [];
        if ($o === []) {
            return $c;
        }
        return new CircuitConfig($c->name,
            isset($o['mode']) ? CircuitBreakerMode::from(strtolower($o['mode'])) : $c->mode,
            $o['failureRateThreshold'] ?? $c->failureRateThreshold, $o['slowCallRateThreshold'] ?? $c->slowCallRateThreshold,
            $o['slowCallMs'] ?? $c->slowCallMs, $o['slidingWindowSeconds'] ?? $c->windowSeconds,
            $o['minimumCalls'] ?? $c->minimumCalls, $o['openSeconds'] ?? $c->openSeconds,
            $o['halfOpenCalls'] ?? $c->halfOpenCalls, $o['halfOpenMaxSeconds'] ?? $c->halfOpenMaxSeconds,
            $o['adaptiveK'] ?? $c->adaptiveK, $c->recordOn, $c->ignoreOn);
    }

    /** @throws AnnotationException */
    private function readOverrides(PropertyContext $props): void {
        $prefix = self::PREFIX . 'instances.';
        foreach ($props->getAll() as $key => $val) {
            $key = (string)$key;
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $rest = substr($key, strlen($prefix));
            $dot = strrpos($rest, '.');
            $field = $dot === false ? '' : substr($rest, $dot + 1);
            $name = $dot === false ? '' : substr($rest, 0, $dot);
            if ($name === '' || ($field !== 'store' && !isset(self::FIELDS[$field]))) {
                throw CircuitBreaker::invalid($key . ' is not a circuit breaker setting (' . implode(', ',
                        array_merge(array_keys(self::FIELDS), ['store'])) . ')');
            }
            $type = self::FIELDS[$field] ?? 'string';
            if ($field === 'mode' && CircuitBreakerMode::tryFrom(strtolower((string)$val)) === null) {
                throw CircuitBreaker::invalid($key . ' must be THRESHOLD or ADAPTIVE');
            }
            if (($type === 'int' && filter_var($val, FILTER_VALIDATE_INT) === false)
                || ($type === 'float' && !is_numeric($val))) {
                throw CircuitBreaker::invalid($key . ' must be a number');
            }
            $this->overrides[$name][$field] = match ($type) {
                'int' => (int)$val,
                'float' => (float)$val,
                default => trim((string)$val),
            };
        }
    }

    private function newHandle(CircuitConfig $config, CircuitStateStore $store): CircuitBreakerHandle {
        return new CircuitBreakerHandle($config, $store, $this->clock,
            function (CircuitConfig $c, CircuitState $from, CircuitState $to, CircuitSnapshot $s): void {
                $why = match (true) {
                    $from === CircuitState::CLOSED => sprintf('failure rate %d%%, slow %d%% of %d calls',
                        (int)round($s->failureRate()), (int)round($s->slowRate()), $s->calls),
                    $from === CircuitState::HALF_OPEN => sprintf('%d of %d trial calls failed, %d slow',
                        $s->trialFailures, $s->trialDone, $s->trialSlow),
                    default => 'open for ' . $c->openSeconds . ' s',
                };
                $line = 'Circuit \'' . $c->name . '\' ' . $from->name . ' -> ' . $to->name . ' (' . $why . ', scope pod)';
                if ($to === CircuitState::CLOSED) {
                    self::logInfo($line);
                } else {
                    self::logWarning($line);
                }
                $this->metric(self::METRIC_TRANSITIONS, ['name' => $c->name, 'from' => strtolower($from->name),
                    'to' => strtolower($to->name)]);
            },
            fn(string $name, string $outcome) => $this->metric(self::METRIC_CALLS, ['name' => $name, 'outcome' => $outcome])
        );
    }

    private function metric(string $metric, array $labels): void {
        try {
            if ($this->appCtx !== null && $this->appCtx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                $this->appCtx->beanByClass(PrometheusMetricRegistry::class)->incrBy($metric, 1, $labels);
            }
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . $metric . ': ' . $e::class);
        }
    }
}
