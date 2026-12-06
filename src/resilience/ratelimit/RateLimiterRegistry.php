<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use Closure;
use dev\winterframework\actuator\ActuatorController;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\resilience\ratelimit\store\FallbackRateLimitStore;
use dev\winterframework\resilience\ratelimit\store\LocalRateLimitStore;
use dev\winterframework\resilience\StoreScope;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SystemClock;
use dev\winterframework\web\http\ClientIpResolver;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\core\web\MatchedRequestMapping;
use ReflectionMethod;
use Throwable;

/**
 * Rate limiters by name (2.4+).
 *
 * Boot, in the master process:
 *  - configure(): reads winter.resilience.ratelimit.* and validates every
 *    #[RateLimited] (limits, names, conflicts);
 *  - modules may register() limiters in init();
 *  - finish(): resolves each limiter's store (no default: a store must be
 *    chosen), creates this pod's Swoole\Table and the overflow rows, and
 *    logs a summary. Nothing is created when no limiter exists.
 * In workers: startWorker() freezes registration and starts the sweeper
 * in HTTP worker 0. Only aggregate, bounded state lives here.
 */
#[Component]
final class RateLimiterRegistry {
    use Wlf4p;

    public const PREFIX = 'winter.resilience.ratelimit.';
    public const GLOBAL_NAME = 'global';
    public const METRIC_REQUESTS = 'ratelimit_requests';
    public const METRIC_FALLBACK = 'ratelimit_store_fallback';
    public const MAX_HEADER_KEY_BYTES = 256;

    /** @var array<string, array{spec: RateLimitSpec, store: string, policy: string, where: string}> */
    private array $declared = [];
    /** @var array<string, RateLimiter> */
    private array $limiters = [];
    /** @var array<string, array<int, RateLimited>> method key => its attributes (bounded by routes) */
    private array $routeAttrs = [];
    /** @var array<string, array{limit?: int, windowSeconds?: int, burst?: int, algorithm?: string, store?: string, onStoreFailure?: string}> */
    private array $overrides = [];
    /** @var array<string, true> limiters whose missing request was reported */
    private array $noRequestReported = [];
    /** @var array<string, object> */
    private array $stores = [];

    private string $defaultStore = '';
    private mixed $hookFlags = 0;
    private string $defaultPolicy = 'local';
    private bool $headersEnabled = true;
    private int $maxKeys = 100000;
    private int $sweepSeconds = 10;
    private bool $denyCacheEnabled = true;
    private int $denyCacheMax = 10000;
    private int $slowMs = 50;
    private ?RateLimited $global = null;
    /** @var string[] */
    private array $globalExclude = [];
    private bool $frozen = false;
    private bool $finished = false;

    private KeyHasher $hasher;
    private ClientIpResolver $ipResolver;
    private ?LocalRateLimitStore $local = null;
    private ?DenyCache $denyCache = null;
    private ?ApplicationContext $appCtx = null;
    private ?PrincipalKeySource $principalSource = null;
    private Clock $clock;

    public function __construct() {
        $this->hasher = new KeyHasher();
        $this->ipResolver = new ClientIpResolver();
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

    /**
     * Reads the settings and declares every #[RateLimited].
     *
     * @throws AnnotationException
     */
    public function configure(ClassResources $resources, PropertyContext $props): void {
        $p = self::PREFIX;
        $this->defaultStore = trim((string)$props->get($p . 'store', ''));
        $this->hookFlags = $props->get('server.swoole.hook_flags', 0);
        $this->defaultPolicy = (string)$props->get($p . 'onStoreFailure', 'local');
        if (!in_array($this->defaultPolicy, FallbackRateLimitStore::POLICIES, true)) {
            throw self::invalid($p . 'onStoreFailure must be local, allow or deny');
        }
        $this->hasher = new KeyHasher((string)$props->get($p . 'keySecret', ''));
        $this->ipResolver = ClientIpResolver::fromProperties($props);
        $this->headersEnabled = (string)$props->get($p . 'headers', 'draft') !== 'none';
        $this->maxKeys = max(1, (int)$props->get($p . 'local.maxKeys', 100000));
        $this->sweepSeconds = max(1, (int)$props->get($p . 'local.sweepSeconds', 10));
        $this->denyCacheEnabled = self::bool($props->get($p . 'denyCache.enabled', true));
        $this->denyCacheMax = max(0, (int)$props->get($p . 'denyCache.maxEntries', 10000));
        $this->slowMs = max(1, (int)$props->get($p . 'redis.slowMs', 50));
        $this->readOverrides($props);

        foreach ($resources as $class) {
            /** @var ClassResource $class */
            foreach ($class->getMethods() as $method) {
                /** @var MethodResource $method */
                $isController = $class->getClass()->getAttributes(\dev\winterframework\stereotype\RestController::class) !== [];
                foreach ($method->getAttributeByNames(RateLimited::class) as $stereo) {
                    if ($stereo instanceof RateLimited) {
                        // Named after the class that declares the method, as the dispatcher and
                        // the aspect name it: one limit for a method inherited by several beans.
                        $m = $method->getMethod();
                        $where = $m->getDeclaringClass()->getName() . '::' . $m->getShortName();
                        if ($isController && !RateLimitedAspect::isRoute($m->getDelegate())) {
                            // Controllers carry no proxy: only routes run aspects (through the dispatcher).
                            throw self::invalid('#[RateLimited] on ' . $class->getClass()->getName() . '::' . $m->getShortName()
                                . '() does nothing: a controller method that is not a route is never intercepted.'
                                . ' Put the limit on the route or on a service method');
                        }
                        $this->declare($stereo, $where);
                    }
                }
                $this->checkRepeatedNames($method, $class);
            }
        }

        if (self::bool($props->get($p . 'global.enabled', false))) {
            $key = KeySource::tryFrom(strtolower((string)$props->get($p . 'global.key', 'ip'))) ?? throw self::invalid(
                $p . 'global.key must be IP, HEADER or GLOBAL');
            // The global limit runs before any interceptor, so no user is known yet: no PRINCIPAL.
            if (!in_array($key, [KeySource::IP, KeySource::HEADER, KeySource::GLOBAL], true)) {
                throw self::invalid($p . 'global.key must be IP, HEADER or GLOBAL (it runs before authentication)');
            }
            $g = new RateLimited(
                name: self::GLOBAL_NAME,
                limit: (int)$props->get($p . 'global.limit', 2000),
                windowSeconds: (int)$props->get($p . 'global.windowSeconds', 1),
                key: $key,
                keyHeader: (string)$props->get($p . 'global.keyHeader', ''),
                store: (string)$props->get($p . 'global.store', ''),
                onStoreFailure: (string)$props->get($p . 'global.onStoreFailure', ''),
                onNoRequest: 'global',
            );
            RateLimited::validate($g, $p . 'global');
            $this->declare($g, $p . 'global');
            $this->global = $g;
            foreach (self::toList($props->get($p . 'global.exclude', [])) as $rx) {
                if (@preg_match('#' . str_replace('#', '\#', $rx) . '#', '') === false) {
                    throw self::invalid($p . 'global.exclude entry is not a valid regular expression: ' . $rx);
                }
                $this->globalExclude[] = '#' . str_replace('#', '\#', $rx) . '#';
            }
        }
    }

    /**
     * Declares a limiter from framework or module code, at boot only (the
     * local table's overflow row is created in the master).
     *
     * @throws AnnotationException WINTER-RATE-0006 after boot
     */
    public function register(string $name, RateLimitSpec $spec, string $store = '', string $onStoreFailure = ''): void {
        if ($this->frozen) {
            throw self::invalid('RateLimiterRegistry::register(\'' . $name . '\') after startup; register limiters in a module init()');
        }
        if (!preg_match(RateLimited::NAME_PATTERN, $name) || $spec->limit < 1 || $spec->windowSeconds < 1) {
            throw self::invalid('limiter \'' . $name . '\' needs a valid name, limit >= 1 and windowSeconds >= 1');
        }
        $this->declareSpec($name, $this->withOverride($name, $spec), $store, $onStoreFailure, 'register(\'' . $name . '\')');
        if ($this->finished) {
            $this->build($name);
        }
    }

    /**
     * Resolves the stores and creates this pod's table (boot, master).
     *
     * @throws AnnotationException
     */
    public function finish(ApplicationContext $appCtx): void {
        $this->appCtx = $appCtx;
        $this->finished = true;
        if ($this->declared === []) {
            return;
        }
        if ($appCtx->hasBeanByClass(PrincipalKeySource::class)) {
            $src = $appCtx->beanByClass(PrincipalKeySource::class);
            $this->principalSource = $src instanceof PrincipalKeySource ? $src : null;
        }
        foreach (array_keys($this->declared) as $name) {
            $this->build($name);
        }
        $this->checkKeySources($appCtx);

        $summary = [];
        foreach ($this->limiters as $l) {
            $summary[] = $l->getName() . ' (' . $l->getSpec()->describe() . ', store ' . $l->getStoreName()
                . ', ' . ($this->storeScope($l->getStoreName()) === StoreScope::CLUSTER ? 'cluster' : 'this pod only') . ')';
        }
        $cluster = false;
        foreach ($this->limiters as $l) {
            $cluster = $cluster || $this->storeScope($l->getStoreName()) === StoreScope::CLUSTER;
        }
        $warning = $cluster ? self::hookWarning($this->hookFlags) : null;
        if ($warning !== null) {
            self::logWarning($warning);
        }
        self::logInfo('Rate limits: ' . implode('; ', $summary) . '. Local table ' . $this->local->getSize()
            . ' rows (' . (int)round($this->local->getMemorySize() / 1048576) . ' MB), keySecret fingerprint '
            . $this->hasher->fingerprint());
    }

    /**
     * A cluster store (Redis) answers over TCP: without SWOOLE_HOOK_TCP every
     * check blocks the whole worker, not one coroutine. Null when hooked.
     */
    public static function hookWarning(mixed $hookFlags): ?string {
        if (!defined('SWOOLE_HOOK_TCP')) {
            return null;
        }
        try {
            $flags = \dev\winterframework\core\app\WinterWebSwooleApplication::resolveHookFlags(
                \dev\winterframework\core\app\WinterWebSwooleApplication::coerceServerArg($hookFlags ?? 0));
        } catch (Throwable) {
            return null;   // the server start reports a bad value
        }
        if (($flags & SWOOLE_HOOK_TCP) !== 0) {
            return null;
        }
        return 'Rate limits use a cluster store but server.swoole.hook_flags lacks SWOOLE_HOOK_TCP: each check'
            . ' blocks the worker while it waits for the store. Set hook_flags: SWOOLE_HOOK_ALL';
    }

    /** Per worker: no more registration; HTTP worker 0 sweeps the local table. */
    public function startWorker(int $workerId, int $httpWorkers): void {
        $this->frozen = true;
        if ($this->local !== null && $workerId === 0 && $workerId < $httpWorkers && class_exists('\Swoole\Timer')) {
            $local = $this->local;
            \Swoole\Timer::tick($this->sweepSeconds * 1000, static function () use ($local): void {
                try {
                    $local->sweep();
                } catch (Throwable $e) {
                    self::logWarning('Rate-limit sweep failed: ' . $e::class);
                }
            });
        }
    }

    /** @internal tests: behave as a started worker */
    public function freeze(): void {
        $this->frozen = true;
    }

    public function isActive(): bool {
        return $this->limiters !== [];
    }

    public function hasGlobal(): bool {
        return $this->global !== null && isset($this->limiters[self::GLOBAL_NAME]);
    }

    public function getLocalStore(): ?LocalRateLimitStore {
        return $this->local;
    }

    public function getIpResolver(): ClientIpResolver {
        return $this->ipResolver;
    }

    /** @throws RateLimitExceededException when $name was never declared */
    public function get(string $name): RateLimiter {
        return $this->limiters[$name] ?? throw new AnnotationException('Rate limiter \'' . $name
            . '\' was not declared at startup')->withWinterErrorCode(RateError::INVALID_RATE_LIMIT);
    }

    /** @return array<string, RateLimiter> */
    public function all(): array {
        return $this->limiters;
    }

    // ---------------------------------------------------------------- per request

    /**
     * Server-wide limit, before routing (2.4+): never for in-process
     * dispatches, actuator routes or global.exclude matches.
     *
     * @throws RateLimitExceededException
     */
    public function checkGlobal(HttpRequest $request, ?MatchedRequestMapping $route): void {
        if (!$this->hasGlobal() || $request instanceof InternalHttpRequest || self::isActuator($route)) {
            return;
        }
        if ($this->globalExclude !== []) {
            // The routing path starts with "/"; a pattern may be written with or without it.
            $path = DispatcherServlet::routingPathOf($request);
            $bare = ltrim($path, '/');
            foreach ($this->globalExclude as $rx) {
                if (preg_match($rx, $path) === 1 || preg_match($rx, $bare) === 1) {
                    return;
                }
            }
        }
        $limiter = $this->limiters[self::GLOBAL_NAME];
        [$source, $raw] = $this->keyFor($this->global, $request, [], null, self::GLOBAL_NAME);
        $d = $limiter->acquireKey($source, $raw, 1);
        if (!$d->allowed) {
            $h = $this->headersEnabled ? RateLimitHeaders::of([[self::GLOBAL_NAME, $limiter->getSpec(), $d]]) : [];
            throw new RateLimitExceededException(self::GLOBAL_NAME, $d, $h, $source);
        }
    }

    /**
     * The #[RateLimited] limits of a controller endpoint, after preHandle()
     * and before the body is bound. Allowed: the RateLimit headers go on
     * $response. Refused: the exception carries them.
     *
     * @throws RateLimitExceededException
     */
    public function checkRoute(MatchedRequestMapping $route, HttpRequest $request, ResponseEntity $response): void {
        $owner = $route->getMapping()->getRefOwner();
        if (!$owner instanceof \dev\winterframework\reflection\ref\RefMethod) {
            return;
        }
        $key = $owner->getDeclaringClass()->getName() . '::' . $owner->getName();
        $attrs = $this->routeAttrs[$key] ??= self::attributesOf($owner->getDelegate());
        if ($attrs === []) {
            return;
        }
        $entries = [];
        foreach ($attrs as $a) {
            $name = $a->name !== '' ? $a->name : $key;
            $limiter = $this->get($name);
            [$source, $raw] = $this->keyFor($a, $request, [], null, $name);
            $d = $limiter->acquireKey($source, $raw, $a->cost);
            if ($a->headers) {
                $entries[] = [$a->name !== '' ? $a->name : 'default', $limiter->getSpec(), $d];
            }
            if (!$d->allowed) {
                // Later limits are not charged for a refused request.
                throw new RateLimitExceededException($name, $d,
                    $this->headersEnabled ? RateLimitHeaders::of($entries) : [], $source);
            }
        }
        if ($this->headersEnabled) {
            RateLimitHeaders::apply($response, RateLimitHeaders::of($entries));
        }
    }

    /**
     * The (source, raw key) of a limit for this call. Raw keys are hashed
     * by the limiter and never logged.
     *
     * @param Closure(): string|null $argExpander evaluates keyExpression (service methods)
     * @return array{0: string, 1: string}
     * @throws RateLimitKeyUnavailableException
     */
    public function keyFor(RateLimited $a, ?HttpRequest $request, array $args, ?Closure $argExpander, string $name): array {
        switch ($a->key) {
            case KeySource::GLOBAL:
                return ['global', '*'];
            case KeySource::ARGUMENT:
                return ['argument', $argExpander !== null ? $argExpander() : ''];
            case KeySource::CUSTOM:
                try {
                    $raw = $this->customResolver($a->keyResolver)->resolve($request, $args);
                } catch (Throwable $e) {
                    self::logWarning('Rate-limit key resolver for \'' . $name . '\' failed (' . $e::class . '); using the client IP');
                    $raw = null;
                }
                if ($raw !== null) {
                    return ['custom', $raw];
                }
                break;
            default:
                break;
        }
        if ($request === null) {
            return $this->noRequest($a, $name);
        }
        if ($a->key === KeySource::HEADER) {
            $v = $request->getFirstHeader($a->keyHeader);
            $v = $v === null ? '' : trim($v);
            if ($v !== '' && strlen($v) <= self::MAX_HEADER_KEY_BYTES) {
                return ['header', $v];
            }
        } elseif ($a->key === KeySource::PRINCIPAL && $this->principalSource !== null) {
            $p = $this->principalSource->principalKey($request);
            if ($p !== null && $p !== '') {
                return ['principal', $p];
            }
        }
        return ['ip', $this->ipResolver->resolve($request)];
    }

    // ---------------------------------------------------------------- internals

    /** @return array{0: string, 1: string} */
    private function noRequest(RateLimited $a, string $name): array {
        $first = !isset($this->noRequestReported[$name]);
        $this->noRequestReported[$name] = true;
        if ($a->onNoRequest === 'global') {
            if ($first) {
                self::logInfo('Rate limit \'' . $name . '\' called without an HTTP request: background callers share one budget');
            }
            return ['norequest', '*'];
        }
        if ($first) {
            self::logError('Rate limit \'' . $name . '\' counts per ' . $a->key->value
                . ' but was called without an HTTP request; set onNoRequest: \'global\' or use another key');
        }
        throw new RateLimitKeyUnavailableException('Rate limit \'' . $name . '\' needs an HTTP request for its '
            . $a->key->value . ' key');
    }

    private function customResolver(string $ref): RateLimitKeyResolver {
        if (isset($this->stores['resolver:' . $ref])) {
            /** @var RateLimitKeyResolver */
            return $this->stores['resolver:' . $ref];
        }
        $ctx = $this->appCtx;
        $r = null;
        if ($ctx !== null && $ctx->hasBeanByName($ref)) {
            $r = $ctx->beanByName($ref);
        } elseif ($ctx !== null && class_exists($ref) && $ctx->hasBeanByClass($ref)) {
            $r = $ctx->beanByClass($ref);
        } elseif (class_exists($ref) && is_subclass_of($ref, RateLimitKeyResolver::class)) {
            $r = new $ref();
        }
        if (!$r instanceof RateLimitKeyResolver) {
            throw self::invalid('keyResolver \'' . $ref . '\' is not a bean or class implementing RateLimitKeyResolver');
        }
        return $this->stores['resolver:' . $ref] = $r;
    }

    /** @throws AnnotationException */
    private function checkKeySources(ApplicationContext $ctx): void {
        foreach ($this->declaredAttributes as [$a, $where]) {
            if ($a->key === KeySource::PRINCIPAL && $this->principalSource === null) {
                throw self::invalid('#[RateLimited] key: PRINCIPAL at ' . $where . ' needs a PrincipalKeySource bean'
                    . ' that returns the id of the logged-in user');
            }
            if ($a->key === KeySource::CUSTOM) {
                $this->customResolver($a->keyResolver);
            }
        }
    }

    /** @var array<int, array{0: RateLimited, 1: string}> */
    private array $declaredAttributes = [];

    /** @throws AnnotationException */
    private function declare(RateLimited $a, string $where): void {
        $name = $a->name !== '' ? $a->name : $where;
        $spec = $this->withOverride($name, new RateLimitSpec($name, $a->limit, $a->windowSeconds, $a->burst, $a->algorithm));
        if ($spec->limit < 1 || $spec->windowSeconds < 1 || $a->cost > $spec->capacity()) {
            throw self::invalid('#[RateLimited] at ' . $where . ' needs limit >= 1, windowSeconds >= 1 and cost <= the limit');
        }
        $this->declaredAttributes[] = [$a, $where];
        $this->declareSpec($name, $spec, $a->store, $a->onStoreFailure, $where);
    }

    /**
     * winter.resilience.ratelimit.limits.<name> over a declared spec.
     *
     * @throws AnnotationException
     */
    private function withOverride(string $name, RateLimitSpec $spec): RateLimitSpec {
        $o = $this->overrides[$name] ?? [];
        if ($o === []) {
            return $spec;
        }
        $alg = isset($o['algorithm']) ? (RateLimitAlgorithm::tryFrom(strtoupper($o['algorithm']))
            ?? throw self::invalid('limits.' . $name . '.algorithm must be SLIDING_WINDOW or TOKEN_BUCKET')) : $spec->algorithm;
        return new RateLimitSpec($name, $o['limit'] ?? $spec->limit, $o['windowSeconds'] ?? $spec->windowSeconds,
            $o['burst'] ?? $spec->burst, $alg);
    }

    /** @throws AnnotationException */
    private function declareSpec(string $name, RateLimitSpec $spec, string $store, string $policy, string $where): void {
        $o = $this->overrides[$name] ?? [];
        $store = $o['store'] ?? ($store !== '' ? $store : $this->defaultStore);
        $policy = $o['onStoreFailure'] ?? ($policy !== '' ? $policy : $this->defaultPolicy);
        if (!in_array($policy, FallbackRateLimitStore::POLICIES, true)) {
            throw self::invalid('onStoreFailure of limiter \'' . $name . '\' must be local, allow or deny');
        }
        if (isset($this->declared[$name])) {
            $d = $this->declared[$name];
            if (!$d['spec']->sameAs($spec) || $d['store'] !== $store || $d['policy'] !== $policy) {
                throw self::invalid('limiter name \'' . $name . '\' is declared with different settings at '
                    . $d['where'] . ' and ' . $where . '; shared limiters need one limit');
            }
            return;
        }
        $this->declared[$name] = ['spec' => $spec, 'store' => $store, 'policy' => $policy, 'where' => $where];
    }

    /** @throws AnnotationException */
    private function build(string $name): void {
        // Created on the first limiter, at boot, in the master: workers inherit the table.
        $this->local ??= new LocalRateLimitStore($this->maxKeys, $this->clock);
        if ($this->denyCacheEnabled) {
            $this->denyCache ??= new DenyCache($this->denyCacheMax);
        }
        $d = $this->declared[$name];
        $storeName = $d['store'];
        if ($storeName === '') {
            throw new AnnotationException('Rate limit \'' . $name . '\' (' . $d['where'] . ') has no store: choose'
                . ' winter.resilience.ratelimit.store: local (this pod only), redis or pdo (cluster)')
                ->withWinterErrorCode(RateError::STORE_NOT_CONFIGURED);
        }
        $store = $this->resolveStore($storeName, $name);
        if (!$store->supports($d['spec']->algorithm)) {
            throw self::invalid('limiter \'' . $name . '\': TOKEN_BUCKET needs store redis'
                . ' (local and pdo support SLIDING_WINDOW)');
        }
        $this->local->ensureOverflowRow($name);
        $fallback = null;
        if ($store->scope() === StoreScope::CLUSTER) {
            $fallback = $this->stores['fallback:' . $storeName] ??= new FallbackRateLimitStore(
                $store, $storeName, $this->local, $this->clock, $this->slowMs,
                fn(string $limiter, string $policy) => $this->metric(self::METRIC_FALLBACK, ['limiter' => $limiter, 'policy' => $policy])
            );
        }
        $this->limiters[$name] = new RateLimiter($d['spec'], $storeName, $store, $fallback, $d['policy'], $this->hasher,
            $this->denyCache, $this->clock,
            fn(string $limiter, string $outcome) => $this->metric(self::METRIC_REQUESTS, ['limiter' => $limiter, 'outcome' => $outcome]));
    }

    /** @throws AnnotationException */
    private function resolveStore(string $storeName, string $limiter): RateLimitStore {
        if ($storeName === 'local') {
            return $this->local;
        }
        if (isset($this->stores[$storeName]) && $this->stores[$storeName] instanceof RateLimitStore) {
            return $this->stores[$storeName];
        }
        $ctx = $this->appCtx;
        $bean = match ($storeName) {
            'redis' => 'redisRateLimitStore',
            'pdo' => 'pdoRateLimitStore',
            default => $storeName,
        };
        $store = ($ctx !== null && $ctx->hasBeanByName($bean)) ? $ctx->beanByName($bean) : null;
        if (!$store instanceof RateLimitStore) {
            $hint = match ($storeName) {
                'redis' => 'store redis needs the winter-data-redis module (RedisModule) with winter.resilience.ratelimit.redis.template',
                'pdo' => 'store pdo is not available in this release; use local or redis',
                default => 'no bean named \'' . $storeName . '\' implementing RateLimitStore',
            };
            throw new AnnotationException('Rate limit \'' . $limiter . '\': ' . $hint)
                ->withWinterErrorCode(RateError::STORE_NOT_CONFIGURED);
        }
        return $this->stores[$storeName] = $store;
    }

    private function storeScope(string $storeName): StoreScope {
        if ($storeName === 'local') {
            return StoreScope::POD;
        }
        $s = $this->stores[$storeName] ?? null;
        return $s instanceof RateLimitStore ? $s->scope() : StoreScope::POD;
    }

    /** @throws AnnotationException */
    private function readOverrides(PropertyContext $props): void {
        $prefix = self::PREFIX . 'limits.';
        $fields = ['limit' => 'int', 'windowSeconds' => 'int', 'burst' => 'int', 'algorithm' => 'string',
            'store' => 'string', 'onStoreFailure' => 'string'];
        foreach ($props->getAll() as $key => $val) {
            $key = (string)$key;
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $rest = substr($key, strlen($prefix));
            $dot = strrpos($rest, '.');
            $field = $dot === false ? '' : substr($rest, $dot + 1);
            if (!isset($fields[$field])) {
                throw self::invalid($key . ' is not a rate limit setting (' . implode(', ', array_keys($fields)) . ')');
            }
            $name = substr($rest, 0, $dot);
            if ($fields[$field] === 'int') {
                if (!is_numeric($val) || (int)$val < 0) {
                    throw self::invalid($key . ' must be a non-negative integer');
                }
                $this->overrides[$name][$field] = (int)$val;
            } else {
                $this->overrides[$name][$field] = (string)$val;
            }
        }
    }

    private function checkRepeatedNames(MethodResource $method, ClassResource $class): void {
        $attrs = $method->getAttributeByNames(RateLimited::class);
        if (count($attrs) < 2) {
            return;
        }
        $names = [];
        foreach ($attrs as $a) {
            if (!$a instanceof RateLimited || $a->name === '' || isset($names[$a->name])) {
                throw self::invalid('repeated #[RateLimited] on ' . $class->getClass()->getName() . '::'
                    . $method->getMethod()->getShortName() . ' need distinct names');
            }
            $names[$a->name] = true;
        }
    }

    /** @return array<int, RateLimited> */
    private static function attributesOf(ReflectionMethod $m): array {
        $out = [];
        foreach ($m->getAttributes(RateLimited::class) as $ra) {
            $out[] = $ra->newInstance();
        }
        return $out;
    }

    private static function isActuator(?MatchedRequestMapping $route): bool {
        $m = $route?->getMapping();
        return $m instanceof RequestMapping && $m->getBeanClass() !== ''
            && is_a($m->getBeanClass(), ActuatorController::class, true);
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

    private static function invalid(string $msg): AnnotationException {
        return new AnnotationException($msg)->withWinterErrorCode(RateError::INVALID_RATE_LIMIT);
    }

    private static function bool(mixed $v): bool {
        return is_bool($v) ? $v : in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return string[] */
    private static function toList(mixed $v): array {
        if (is_string($v)) {
            $v = $v === '' ? [] : explode(',', $v);
        }
        return is_array($v) ? array_values(array_filter(array_map(static fn($x) => trim((string)$x), $v),
            static fn($x) => $x !== '')) : [];
    }
}
