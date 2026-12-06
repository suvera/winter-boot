<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

require_once __DIR__ . '/../fixtures/scheduling/SchedulingFixtures.php';

use dev\winterframework\core\context\WinterServer;
use dev\winterframework\pdbc\datasource\DataSourceConfig;
use dev\winterframework\pdbc\lock\PdoLockManager;
use dev\winterframework\pdbc\pdo\PdoDataSource;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use Swoole\Coroutine;
use winterBootTests\Fixtures\Scheduling\SchedTarget;
use winterBootTests\Fixtures\Scheduling\SchedTestCtx;
use winterBootTests\Support\TestCase;

/**
 * Doc 05 §12: onePodOnly against a real lock store. Each "pod" is an
 * executor with its own shared table and PdoLockManager on one SQLite file,
 * ticking every 200 ms on the real clock, like a scheduler process.
 */
final class ScheduledCronSwooleTest extends TestCase {

    private static function lockFile(): string {
        return sys_get_temp_dir() . '/wb-sched-lock-' . getmypid() . '-' . mt_rand() . '.sqlite';
    }

    private static function manager(string $file): PdoLockManager {
        $config = new DataSourceConfig();
        $config->setName('pod' . mt_rand());
        $config->setUrl('sqlite:' . $file);
        return new PdoLockManager(new PdoDataSource($config), pollMs: 5);
    }

    /** @return array{0: ScheduledTaskPoolExecutor, 1: SchedTarget} */
    private static function pod(string $file, ?SchedTarget $target = null): array {
        $target ??= new SchedTarget();
        $server = (new \ReflectionClass(WinterServer::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(WinterServer::class, 'scheduledTables'))->setValue($server, [1 => ScheduledTaskPoolExecutor::createTable(50)]);
        $ex = (new \ReflectionClass(ScheduledTaskPoolExecutor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))->setValue($ex, $server);
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'appCtx'))->setValue($ex,
            new SchedTestCtx([SchedTarget::class => $target], ['m' => self::manager($file)]));
        return [$ex, $target];
    }

    private static function enqueue(ScheduledTaskPoolExecutor $ex, Scheduled $s, string $method = 'work'): ScheduledTaskDefinition {
        $def = ScheduledTaskDefinition::fromAttribute($ex->getRegistry()->nextId(), $s, SchedTarget::class, $method,
            new SchedulingDefaults(zone: 'UTC', lockManager: 'm'));
        $ex->enqueueDefinition($def);
        return $def;
    }

    /**
     * Deterministic ticks: pod i calls executeAll() once at F + $offsets[i]
     * for each fire F, like a 200 ms scheduler tick landing at that phase.
     *
     * @param int[] $fires
     */
    private static function tickAt(array $pods, array $offsets, array $fires): void {
        Coroutine\run(function () use ($pods, $offsets, $fires): void {
            foreach ($pods as $i => $ex) {
                go(function () use ($ex, $offsets, $i, $fires): void {
                    foreach ($fires as $fire) {
                        $wait = $fire + $offsets[$i] - microtime(true);
                        if ($wait > 0.001) {
                            Coroutine::sleep($wait);
                        }
                        $ex->executeAll(1);
                    }
                    Coroutine::sleep(0.3);
                });
            }
        });
    }

    /** Tick each pod every 200 ms until $until. */
    private static function runPods(array $pods, array $offsets, float $until): void {
        Coroutine\run(function () use ($pods, $offsets, $until): void {
            foreach ($pods as $i => $ex) {
                go(function () use ($ex, $offsets, $i, $until): void {
                    if ($offsets[$i] > 0.001) {
                        Coroutine::sleep($offsets[$i]);
                    }
                    while (microtime(true) < $until) {
                        $ex->executeAll(1);
                        Coroutine::sleep(0.2);
                    }
                    Coroutine::sleep(0.3);
                });
            }
        });
    }

    /** The next 5 even-second fires after now. @return int[] */
    private static function fiveFires(): array {
        $first = (intdiv(time(), 2) + 1) * 2;
        return [$first, $first + 2, $first + 4, $first + 6, $first + 8];
    }

    /** @return array<int, int> runs per 2-second fire */
    private static function runsPerFire(SchedTarget ...$targets): array {
        $out = [];
        foreach ($targets as $t) {
            foreach ($t->calls as $at) {
                $fire = intdiv((int)floor($at), 2) * 2;
                $out[$fire] = ($out[$fire] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }

    private static function startOnEvenSecond(): float {
        $now = microtime(true);
        $start = (intdiv((int)$now, 2) + 1) * 2 + 0.05;
        usleep((int)(($start - $now) * 1e6));
        return $start;
    }

    public function testHeartbeatExtendsLease(): void {
        $file = self::lockFile();
        [$ex] = self::pod($file);
        $def = self::enqueue($ex, new Scheduled(cron: '0 * * * * *', onePodOnly: true, lockAtMostFor: 3));
        $other = self::manager($file);
        $stolen = 0;
        $ran = false;
        Coroutine\run(function () use ($ex, $def, $other, &$stolen, &$ran): void {
            $now = time();
            go(function () use ($other, $def, &$stolen): void {
                for ($i = 0; $i < 9; $i++) {
                    Coroutine::sleep(0.5);
                    if ($other->provideLock($def->lockName, 3)->tryLock(0)) {
                        $stolen++;
                    }
                }
            });
            $ex->getLockRunner()->run($def, $now, $now + 60, function () use (&$ran): void {
                Coroutine::sleep(5);
                $ran = true;
            });
        });
        @unlink($file);
        $this->assertTrue($ran);
        $this->assertSame(0, $stolen, 'a 3 s lease kept for a 5 s run by the heartbeat');
    }

    public function testTwoSchedulersOneRun(): void {
        // Short job, staggered ticks: exactly one run per fire with the auto lockAtLeastFor (1 s for minGap 2).
        $file = self::lockFile();
        [$a, $ta] = self::pod($file);
        [$b, $tb] = self::pod($file);
        $ta->sleep = $tb->sleep = 0.05;
        self::enqueue($a, new Scheduled(cron: '*/2 * * * * *', onePodOnly: true));
        self::enqueue($b, new Scheduled(cron: '*/2 * * * * *', onePodOnly: true));
        // B's tick lands 150 ms after A's, after A's 50 ms run has finished.
        self::tickAt([$a, $b], [0.02, 0.17], self::fiveFires());
        $perFire = self::runsPerFire($ta, $tb);
        @unlink($file);
        $this->assertSame(5, count($perFire), json_encode($perFire));
        $this->assertSame([1], array_values(array_unique($perFire)), 'one run per fire: ' . json_encode($perFire));
    }

    public function testExplicitZeroAtLeastForRunsTwicePerFire(): void {
        // Documents why 0 is not the default: the lease is released before the late pod's tick.
        $file = self::lockFile();
        [$a, $ta] = self::pod($file);
        [$b, $tb] = self::pod($file);
        $ta->sleep = $tb->sleep = 0.05;
        self::enqueue($a, new Scheduled(cron: '*/2 * * * * *', onePodOnly: true, lockAtLeastFor: 0));
        self::enqueue($b, new Scheduled(cron: '*/2 * * * * *', onePodOnly: true, lockAtLeastFor: 0));
        self::tickAt([$a, $b], [0.02, 0.17], array_slice(self::fiveFires(), 0, 3));
        $perFire = self::runsPerFire($ta, $tb);
        @unlink($file);
        $this->assertSame([2, 2, 2], array_values($perFire), 'two runs per fire: ' . json_encode($perFire));
    }

    public function testFixedRateDifferentBootTimesShareFires(): void {
        $file = self::lockFile();
        [$a, $ta] = self::pod($file);
        [$b, $tb] = self::pod($file);
        self::startOnEvenSecond();
        usleep(250000);
        $da = self::enqueue($a, new Scheduled(fixedRate: 2, onePodOnly: true));
        usleep(800000);
        $db = self::enqueue($b, new Scheduled(fixedRate: 2, onePodOnly: true));
        $rows = fn($ex) => array_values(iterator_to_array((new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))
            ->getValue($ex)->getScheduledTable(1)->getTable()))[0]['nextRun'];
        $this->assertSame(0, $rows($a) % 2, 'epoch grid');
        $this->assertTrue($rows($b) - $rows($a) <= 2, 'both pods on the same grid');
        $first = max($rows($a), $rows($b));
        self::tickAt([$a, $b], [0.02, 0.17], [$first, $first + 2, $first + 4, $first + 6]);
        $perFire = self::runsPerFire($ta, $tb);
        @unlink($file);
        $this->assertSame(4, count($perFire), json_encode($perFire));
        $this->assertSame([1], array_values(array_unique($perFire)), 'one run per fire: ' . json_encode($perFire));
        $this->assertSame($da->lockName, $db->lockName);
    }

    public function testLongJobDoesNotBlockOtherTaskCoroutines(): void {
        $file = self::lockFile();
        $target = new SchedTarget();
        [$ex] = self::pod($file, $target);
        self::enqueue($ex, new Scheduled(fixedDelay: 600), 'work');
        self::enqueue($ex, new Scheduled(fixedRate: 1), 'other');
        $target->sleep = 2.5;
        self::runPods([$ex], [0.0], microtime(true) + 2.4);
        @unlink($file);
        // calls: 1 from work (sleeping 2.5 s) + >= 2 from other meanwhile.
        $this->assertTrue(count($target->calls) >= 3, 'fixed-rate task kept running: ' . count($target->calls));
    }
}
