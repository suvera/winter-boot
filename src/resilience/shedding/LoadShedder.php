<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\shedding;

use dev\winterframework\actuator\ActuatorController;
use dev\winterframework\core\app\WinterWebSwooleApplication;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SystemClock;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\InternalHttpRequest;
use Swoole\Atomic;
use Swoole\Atomic\Long;
use Throwable;

/**
 * Adaptive load shedding (2.4+, winter.resilience.shedding, off by default).
 * Before routing, a worker refuses a request with 503 when the pod's CPU is
 * above cpuThreshold (or it shed within coolOffMs) and the worker already
 * has more requests in flight than it has shown it can serve (BBR).
 *
 * The CPU value is pod-wide: HTTP worker 0 samples it every 250 ms into a
 * Swoole\Atomic created in the master; a worker that finds it older than
 * 1 s (worker 0 busy) samples itself, at most every 250 ms. In-flight counts
 * and the BBR window are per worker: the worker is what queues.
 *
 * Never shed: internal dispatches (MCP tool calls), actuator routes at any
 * path, and the exclude patterns. Needs coroutine hooks: without them a
 * worker runs one request at a time and the gate could never fire.
 */
#[Component]
final class LoadShedder {
    use Wlf4p;

    public const PREFIX = 'winter.resilience.shedding.';
    public const SAMPLE_MS = 250;
    public const STALE_MS = 1000;
    public const DECAY = 0.95;
    public const METRIC = 'load_shed_requests';

    private bool $enabled = false;
    private int $cpuThreshold = 800;
    private int $windowSeconds = 10;
    private int $buckets = 100;
    private int $coolOffMs = 1000;
    /** @var string[] */
    private array $exclude = [];

    private ?Atomic $cpu = null;
    private ?Long $sampledAt = null;
    private ?BbrWindow $window = null;
    private ?CpuSampler $sampler = null;
    private ?ApplicationContext $appCtx = null;
    private Clock $clock;
    private int $inFlight = 0;
    private int $startedMs = 0;
    private int $lastShedMs = 0;
    private int $lastOwnSampleMs = 0;
    private bool $shedding = false;

    public function __construct() {
        $this->clock = new SystemClock();
    }

    public static function of(?ApplicationContext $appCtx): ?self {
        try {
            if ($appCtx !== null && $appCtx->hasBeanByClass(self::class)) {
                $s = $appCtx->beanByClass(self::class);
                return $s instanceof self ? $s : null;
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

    /** @internal tests */
    public function setSampler(CpuSampler $sampler): void {
        $this->sampler = $sampler;
    }

    /** @internal tests: publish a CPU value as if worker 0 had sampled it at $atMs. */
    public function publishCpu(int $permille, int $atMs): void {
        $this->cpu?->set($permille);
        $this->sampledAt?->set($atMs);
    }

    /**
     * Startup, in the master: checks the settings and creates the shared CPU value.
     *
     * @throws AnnotationException
     */
    public function configure(PropertyContext $props, ?ApplicationContext $appCtx = null): void {
        $p = self::PREFIX;
        $this->appCtx = $appCtx;
        $this->enabled = in_array(strtolower((string)$props->get($p . 'enabled', false)), ['1', 'true', 'yes', 'on'], true);
        if (!$this->enabled) {
            return;
        }
        $this->cpuThreshold = (int)$props->get($p . 'cpuThreshold', 800);
        $this->windowSeconds = (int)$props->get($p . 'windowSeconds', 10);
        $this->buckets = (int)$props->get($p . 'buckets', 100);
        $this->coolOffMs = (int)$props->get($p . 'coolOffMs', 1000);
        $bad = match (true) {
            $this->cpuThreshold < 0 || $this->cpuThreshold > 1000 => 'cpuThreshold must be 0..1000 (permille)',
            $this->windowSeconds < 1 => 'windowSeconds must be >= 1',
            $this->buckets < 1 || $this->buckets > 1000 => 'buckets must be 1..1000',
            $this->coolOffMs < 0 => 'coolOffMs must be >= 0',
            default => null,
        };
        if ($bad !== null) {
            throw new AnnotationException($p . $bad)->withWinterErrorCode(RateError::INVALID_RATE_LIMIT);
        }
        foreach ((array)$props->get($p . 'exclude', []) as $rx) {
            $rx = (string)$rx;
            $re = '#' . str_replace('#', '\\#', $rx) . '#';
            if (@preg_match($re, '') === false) {
                throw new AnnotationException($p . 'exclude has an invalid pattern: ' . $rx)
                    ->withWinterErrorCode(RateError::INVALID_RATE_LIMIT);
            }
            $this->exclude[] = $re;
        }
        $flags = self::hookFlags($props->get('server.swoole.hook_flags', 0));
        if ($flags === 0) {
            throw new AnnotationException('Load shedding needs coroutine hooks: set server.swoole.hook_flags'
                . ' (for example SWOOLE_HOOK_ALL) or disable ' . $p . 'enabled')
                ->withWinterErrorCode(RateError::SHEDDING_NEEDS_HOOKS);
        }
        if (defined('SWOOLE_HOOK_ALL') && $flags !== null && ($flags & SWOOLE_HOOK_ALL) !== SWOOLE_HOOK_ALL) {
            self::logWarning('Load shedding sees only the concurrency server.swoole.hook_flags allows: calls that are'
                . ' not hooked (for example PDO without SWOOLE_HOOK_PDO_PGSQL) block the worker');
        }
        $this->window = new BbrWindow($this->windowSeconds, $this->buckets);
        $this->cpu = new Atomic(0);
        $this->sampledAt = new Long(0);
        $this->sampler ??= new CpuSampler();
        if ($this->sampler->source() === 'none') {
            self::logWarning('Load shedding cannot read the CPU (no cgroup cpu.stat, cpuacct.usage or /proc/stat):'
                . ' the CPU stays 0 and no request is shed');
        }
        self::logInfo('Load shedding on: cpu > ' . $this->cpuThreshold . ' permille and in-flight above the BBR'
            . ' estimate (window ' . $this->windowSeconds . ' s), CPU from ' . $this->sampler->source());
    }

    public function isActive(): bool {
        return $this->enabled && $this->window !== null;
    }

    /** Per HTTP worker: start of warm-up; worker 0 samples the CPU every 250 ms. */
    public function startWorker(int $workerId, int $httpWorkers): void {
        if (!$this->isActive()) {
            return;
        }
        $this->startedMs = $this->clock->nowMs();
        if ($workerId === 0 && $workerId < $httpWorkers && class_exists('\Swoole\Timer')) {
            \Swoole\Timer::tick(self::SAMPLE_MS, function (): void {
                try {
                    $this->sampleNow();
                } catch (Throwable $e) {
                    self::logWarning('CPU sampling failed: ' . $e::class);
                }
            });
        }
    }

    /**
     * Before routing: throws when this request is shed. Returns whether the
     * request is subject to shedding, so only those are counted in flight
     * and in the window (actuator probes and excluded paths are not).
     *
     * @throws LoadSheddingException
     */
    public function check(HttpRequest $request, ?MatchedRequestMapping $route): bool {
        if (!$this->isActive() || $request instanceof InternalHttpRequest || self::isActuator($route)
            || $this->excluded($request)) {
            return false;
        }
        $now = $this->clock->nowMs();
        if (!$this->shouldShed($now, $this->cpuNow($now), $this->inFlight)) {
            return true;
        }
        $this->metric($route === null ? 'unmatched' : DispatcherServlet::routeLabel($route));
        throw new LoadSheddingException();
    }

    /** The gate, from its inputs (pure apart from the shed bookkeeping). */
    public function shouldShed(int $nowMs, int $cpuPermille, int $inFlight): bool {
        if ($nowMs - $this->startedMs < $this->windowSeconds * 1000) {
            return false;   // warm-up: no statistics yet
        }
        $cpuHot = $cpuPermille > $this->cpuThreshold;
        $hot = $cpuHot || ($this->lastShedMs > 0 && $nowMs - $this->lastShedMs < $this->coolOffMs);
        $max = $hot ? $this->window?->maxInFlight($nowMs) : null;
        $shed = $hot && $max !== null && $inFlight > $max;
        if ($shed) {
            if ($cpuHot) {
                // Only a shed on high CPU starts the cool-off: sheds during it must not renew it.
                $this->lastShedMs = $nowMs;
            }
            if (!$this->shedding) {
                $this->shedding = true;
                self::logWarning('Load shedding on worker ' . getmypid() . ': cpu ' . $cpuPermille . ' permille, in flight '
                    . $inFlight . ' > ' . $max);
            }
        } elseif ($this->shedding && $nowMs - $this->lastShedMs >= $this->coolOffMs) {
            $this->shedding = false;
            self::logInfo('Load shedding stopped on worker ' . getmypid());
        }
        return $shed;
    }

    /** Around routeRequest(): one more request in flight on this worker. */
    public function enter(): int {
        $this->inFlight++;
        return $this->clock->nowMs();
    }

    /** In the finally after routeRequest(): the request is done (streams count until they end). */
    public function leave(int $startMs): void {
        $this->inFlight = max(0, $this->inFlight - 1);
        $now = $this->clock->nowMs();
        $this->window?->add($now, $now - $startMs);
    }

    public function inFlight(): int {
        return $this->inFlight;
    }

    /** The shared CPU value; resampled by this worker when worker 0's is stale. */
    public function cpuNow(int $nowMs): int {
        if ($this->cpu === null || $this->sampledAt === null) {
            return 0;
        }
        if ($nowMs - $this->sampledAt->get() > self::STALE_MS && $nowMs - $this->lastOwnSampleMs >= self::SAMPLE_MS) {
            $this->lastOwnSampleMs = $nowMs;
            $this->sampleNow();
        }
        return $this->cpu->get();
    }

    /** Samples the CPU and publishes the decayed value with its time. */
    public function sampleNow(): void {
        if ($this->cpu === null || $this->sampledAt === null || $this->sampler === null) {
            return;
        }
        $sample = $this->sampler->sample(hrtime(true));
        if ($sample === null) {
            return;
        }
        $decayed = (int)round($this->cpu->get() * self::DECAY + $sample * (1 - self::DECAY));
        $this->cpu->set($decayed);
        $this->sampledAt->set($this->clock->nowMs());
    }

    private function excluded(HttpRequest $request): bool {
        if ($this->exclude === []) {
            return false;
        }
        $path = DispatcherServlet::routingPathOf($request);
        $bare = ltrim($path, '/');
        foreach ($this->exclude as $rx) {
            if (preg_match($rx, $path) === 1 || preg_match($rx, $bare) === 1) {
                return true;
            }
        }
        return false;
    }

    private static function isActuator(?MatchedRequestMapping $route): bool {
        $m = $route?->getMapping();
        return $m instanceof RequestMapping && $m->getBeanClass() !== ''
            && is_a($m->getBeanClass(), ActuatorController::class, true);
    }

    private static function hookFlags(mixed $value): ?int {
        try {
            return WinterWebSwooleApplication::resolveHookFlags(WinterWebSwooleApplication::coerceServerArg($value ?? 0));
        } catch (Throwable) {
            return null;   // the server start reports a bad value
        }
    }

    private function metric(string $route): void {
        try {
            if ($this->appCtx !== null && $this->appCtx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                $this->appCtx->beanByClass(PrometheusMetricRegistry::class)->incrBy(self::METRIC, 1, ['route' => $route]);
            }
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . self::METRIC . ': ' . $e::class);
        }
    }
}
