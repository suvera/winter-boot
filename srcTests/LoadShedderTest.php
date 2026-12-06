<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\actuator\DefaultActuatorController;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\resilience\shedding\BbrWindow;
use dev\winterframework\resilience\shedding\CpuSampler;
use dev\winterframework\resilience\shedding\LoadShedder;
use dev\winterframework\resilience\shedding\LoadSheddingException;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\util\Clock;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.6: adaptive load shedding, with a fake clock and fixture CPU files. */
final class LoadShedderTest extends TestCase {
    private const ON = ['winter.resilience.shedding.enabled' => true, 'server.swoole.hook_flags' => 'SWOOLE_HOOK_ALL',
        'winter.resilience.shedding.windowSeconds' => 1, 'winter.resilience.shedding.buckets' => 10];

    private object $clock;

    private function shedder(array $props = []): LoadShedder {
        $this->clock = new class implements Clock {
            public int $ms = 1_000_000;

            public function nowMs(): int {
                return $this->ms;
            }
        };
        $s = new LoadShedder();
        $s->setClock($this->clock);
        $s->setSampler(new CpuSampler('/nonexistent', '/nonexistent'));
        $s->configure(new McpTestProps(array_merge(self::ON, $props)));
        $s->startWorker(1, 2);   // not worker 0: no timer
        return $s;
    }

    /** Past warm-up, with a served history of 4 requests of 50 ms per 100 ms bucket: maxInFlight 2. */
    private function warm(LoadShedder $s): void {
        $this->clock->ms += 1000;
        for ($b = 0; $b < 3; $b++) {
            for ($i = 0; $i < 4; $i++) {
                $t = $s->enter();
                $this->clock->ms += 0;
                $s->leave($t - 50);
            }
            $this->clock->ms += 100;
        }
    }

    private static function request(string $uri = '/orders'): HttpRequest {
        return new class($uri) extends HttpRequest {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(string $uri) {
                $this->headers = new HttpHeaders();
                $this->method = 'GET';
                $this->uri = $uri;
                $this->queryParams = $this->postParams = $this->cookies = $this->files = [];
            }
        };
    }

    private static function sheds(LoadShedder $s, ?HttpRequest $req = null, ?MatchedRequestMapping $route = null): bool {
        try {
            $s->check($req ?? self::request(), $route);
            return false;
        } catch (LoadSheddingException) {
            return true;
        }
    }

    private static function busy(LoadShedder $s, int $n): void {
        for ($i = 0; $i < $n; $i++) {
            $s->enter();
        }
    }

    public function testBbrWindowEstimate(): void {
        $w = new BbrWindow(1, 10);
        $this->assertSame(null, $w->maxInFlight(1000), 'no history');
        for ($i = 0; $i < 4; $i++) {
            $w->add(1000, 50);
        }
        $this->assertSame(null, $w->maxInFlight(1050), 'the bucket being filled is left out');
        // maxPass 4 x minRt 50 ms x 10 buckets / 1000 ms
        $this->assertSame(2, $w->maxInFlight(1100));
        $this->assertSame(null, $w->maxInFlight(1100 + 1000), 'old buckets fall out of the window');
    }

    public function testOneFastRequestDoesNotCollapseTheEstimate(): void {
        $w = new BbrWindow(1, 10);
        for ($i = 0; $i < 20; $i++) {
            $w->add(1000, 50);
        }
        $w->add(1000, 1);   // one health probe or fast 429
        // average 47.7 ms x 21 passes x 10 / 1000 = 10.0..; the fastest call alone would give 1
        $this->assertTrue($w->maxInFlight(1100) >= 10, 'estimate ' . $w->maxInFlight(1100));
    }

    public function testCoolOffDoesNotRenewItself(): void {
        $s = $this->shedder();
        $this->warm($s);
        self::busy($s, 10);
        $s->publishCpu(900, $this->clock->ms);
        $this->assertTrue(self::sheds($s), 'a hot shed starts the cool-off');
        $s->publishCpu(100, $this->clock->ms);
        $shed = [];
        for ($i = 0; $i < 6; $i++) {
            for ($j = 0; $j < 5; $j++) {
                $this->clock->ms += 100;
                for ($k = 0; $k < 4; $k++) {
                    $s->leave($s->enter() - 50);   // the worker keeps serving: the estimate stays 2
                }
            }
            $s->publishCpu(100, $this->clock->ms);
            $shed[] = self::sheds($s);
        }
        $this->assertSame([true, false, false, false, false, false], $shed,
            'it ends coolOffMs after the last shed on high CPU, however busy the worker stays');
    }

    public function testNoShedBelowCpu(): void {
        $s = $this->shedder();
        $this->warm($s);
        self::busy($s, 10);
        $s->publishCpu(500, $this->clock->ms);
        $this->assertFalse(self::sheds($s));
    }

    public function testShedWhenCpuHighAndInflightAboveEstimate(): void {
        $s = $this->shedder();
        $this->warm($s);
        $s->publishCpu(900, $this->clock->ms);
        self::busy($s, 2);
        $this->assertFalse(self::sheds($s), 'in flight 2 is not above the estimate of 2');
        self::busy($s, 1);
        $this->assertTrue(self::sheds($s), 'in flight 3 > 2 with cpu 900 > 800');
    }

    public function testCoolOffKeepsSheddingBriefly(): void {
        $s = $this->shedder();
        $this->warm($s);
        self::busy($s, 3);
        $s->publishCpu(900, $this->clock->ms);
        $this->assertTrue(self::sheds($s));
        $s->publishCpu(100, $this->clock->ms);
        $this->clock->ms += 500;
        $this->assertTrue(self::sheds($s), 'within coolOffMs the CPU need not be high');
        $this->clock->ms += 1100;
        $s->publishCpu(100, $this->clock->ms);
        $this->assertFalse(self::sheds($s), 'after coolOffMs it stops');
    }

    public function testWarmupNeverSheds(): void {
        $s = $this->shedder(['winter.resilience.shedding.windowSeconds' => 10]);
        $w = new \ReflectionProperty($s, 'window');
        $win = new BbrWindow(10, 10);
        for ($i = 0; $i < 4; $i++) {
            $win->add($this->clock->ms - 2000, 50);
        }
        $w->setValue($s, $win);
        self::busy($s, 50);
        $s->publishCpu(1000, $this->clock->ms);
        $this->clock->ms += 9000;
        $this->assertFalse(self::sheds($s), 'not in the first windowSeconds after the worker started');
        for ($i = 0; $i < 4; $i++) {
            $win->add($this->clock->ms, 50);
        }
        $this->assertTrue($s->shouldShed($this->clock->ms + 1001, 1000, 50), 'after warm-up it would');
    }

    public function testActuatorAlwaysExempt(): void {
        $s = $this->shedder();
        $this->warm($s);
        self::busy($s, 10);
        $s->publishCpu(1000, $this->clock->ms);
        $m = new RequestMapping('probes/live');
        $m->setBeanClass(DefaultActuatorController::class);
        $this->assertFalse(self::sheds($s, self::request('/probes/live'), new MatchedRequestMapping($m, [])),
            'an actuator route at a custom path');
        $this->assertTrue(self::sheds($s), 'other routes are shed');
    }

    public function testExcludeAndInternalDispatchNeverShed(): void {
        $s = $this->shedder(['winter.resilience.shedding.exclude' => ['^/?login']]);
        $this->warm($s);
        self::busy($s, 10);
        $s->publishCpu(1000, $this->clock->ms);
        $this->assertFalse(self::sheds($s, self::request('/login')));
        $internal = new class extends \dev\winterframework\web\http\InternalHttpRequest {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct() {
            }
        };
        $this->assertFalse(self::sheds($s, $internal));
    }

    public function testInFlightAccounting(): void {
        $s = $this->shedder();
        $a = $s->enter();
        $b = $s->enter();
        $this->assertSame(2, $s->inFlight());
        $s->leave($a);
        $s->leave($b);
        $s->leave($b);
        $this->assertSame(0, $s->inFlight(), 'never below zero');
    }

    private static function cgroup(array $files): string {
        $dir = sys_get_temp_dir() . '/wb-cg-' . getmypid() . '-' . bin2hex(random_bytes(3));
        foreach ($files as $name => $content) {
            @mkdir(dirname($dir . '/' . $name), 0700, true);
            file_put_contents($dir . '/' . $name, $content);
        }
        return $dir;
    }

    private static function rm(string $dir): void {
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testStaleCpuSampleResampledByReader(): void {
        $dir = self::cgroup(['cpu.stat' => "usage_usec 0\n", 'cpu.max' => "200000 100000\n"]);
        try {
            $s = $this->shedder();
            $s->setSampler(new CpuSampler($dir, '/nonexistent'));
            $s->publishCpu(0, $this->clock->ms);
            $this->clock->ms += 500;
            $this->assertSame(0, $s->cpuNow($this->clock->ms), 'a fresh value is read as is');
            $this->clock->ms += 600;   // 1.1 s old: worker 0 is stuck
            $s->cpuNow($this->clock->ms);   // first own sample: a baseline
            file_put_contents($dir . '/cpu.stat', "usage_usec 99999999999\n");
            $this->clock->ms += 300;
            $s->publishCpu(0, $this->clock->ms - 2000);
            $cpu = $s->cpuNow($this->clock->ms);
            $this->assertTrue($cpu > 0, 'the reader sampled itself: ' . $cpu);
        } finally {
            self::rm($dir);
        }
    }

    public function testCgroupV2Cpu(): void {
        $dir = self::cgroup(['cpu.stat' => "usage_usec 1000000\nuser_usec 1\n", 'cpu.max' => "200000 100000\n"]);
        try {
            $c = new CpuSampler($dir, '/nonexistent');
            $this->assertSame('cgroup v2', $c->source());
            $this->assertSame(2.0, $c->cores());
            $this->assertSame(null, $c->sample(0));
            file_put_contents($dir . '/cpu.stat', "usage_usec 1500000\n");   // 0.5 s of CPU in 0.5 s, of 2 cores
            $this->assertSame(500, $c->sample(500_000_000));
        } finally {
            self::rm($dir);
        }
    }

    public function testCgroupV1Cpu(): void {
        $dir = self::cgroup(['cpuacct/cpuacct.usage' => "1000000000\n", 'cpu/cpu.cfs_quota_us' => "400000\n",
            'cpu/cpu.cfs_period_us' => "100000\n"]);
        try {
            $c = new CpuSampler($dir, '/nonexistent');
            $this->assertSame('cgroup v1', $c->source());
            $this->assertSame(4.0, $c->cores());
            $c->sample(0);
            file_put_contents($dir . '/cpuacct/cpuacct.usage', "4000000000\n");   // 3 s of CPU in 1 s, of 4 cores
            $this->assertSame(750, $c->sample(1_000_000_000));
            file_put_contents($dir . '/cpu/cpu.cfs_quota_us', "-1\n");
            $this->assertSame(3.0, (new CpuSampler($dir, '/nonexistent', 3.0))->cores(), 'no quota: the host CPUs');
        } finally {
            self::rm($dir);
        }
    }

    public function testProcStatCpu(): void {
        $dir = self::cgroup(['stat' => "cpu  100 0 100 800 0 0 0 0 0 0\ncpu0 1 1 1 1\n"]);
        try {
            $c = new CpuSampler('/nonexistent', $dir . '/stat');
            $this->assertSame('proc', $c->source());
            $c->sample(0);
            file_put_contents($dir . '/stat', "cpu  250 0 250 900 0 0 0 0 0 0\n");   // busy 300 of 400
            $this->assertSame(750, $c->sample(1));
        } finally {
            self::rm($dir);
        }
    }

    public function test503WithRetryAfter(): void {
        $e = new LoadSheddingException();
        $this->assertSame(503, $e->getStatus()->getValue());
        $this->assertSame(['Retry-After' => '1'], $e->getResponseHeaders());
        $this->assertSame(RateError::LOAD_SHED, $e->getWinterErrorCode());
        $this->assertSame('Service temporarily unavailable', $e->getMessage());
    }

    public function testSheddingRefusedWithHookFlagsZero(): void {
        foreach ([[], ['server.swoole.hook_flags' => 0]] as $props) {
            $s = new LoadShedder();
            try {
                $s->configure(new McpTestProps(array_merge(
                    ['winter.resilience.shedding.enabled' => true], $props)));
                throw new AssertionFailed('expected a startup error');
            } catch (AnnotationException $e) {
                $this->assertSame(RateError::SHEDDING_NEEDS_HOOKS, $e->getWinterErrorCode());
                $this->assertTrue(str_contains($e->getMessage(), 'server.swoole.hook_flags'));
            }
        }
    }

    public function testOffByDefaultAndInvalidValues(): void {
        $s = new LoadShedder();
        $s->configure(new McpTestProps([]));
        $this->assertFalse($s->isActive());
        foreach (['cpuThreshold' => 1001, 'windowSeconds' => 0, 'buckets' => 0, 'coolOffMs' => -1, 'exclude' => ['(']] as $k => $v) {
            try {
                (new LoadShedder())->configure(new McpTestProps(array_merge(self::ON, ['winter.resilience.shedding.' . $k => $v])));
                throw new AssertionFailed('expected a startup error for ' . $k);
            } catch (AnnotationException $e) {
                $this->assertSame(RateError::INVALID_RATE_LIMIT, $e->getWinterErrorCode(), $k);
            }
        }
    }
}
