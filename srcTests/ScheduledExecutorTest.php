<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/scheduling/SchedulingFixtures.php';

use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\context\WinterTable;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\SchedulingTaskException;
use dev\winterframework\task\scheduling\FireGrid;
use dev\winterframework\task\scheduling\MissedRun;
use dev\winterframework\task\scheduling\ScheduledRunOutcome;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\test\FakeClock;
use dev\winterframework\util\concurrent\DefaultLockManager;
use dev\winterframework\util\concurrent\StoreLockManager;
use Swoole\Coroutine;
use winterBootTests\Fixtures\Scheduling\ClockLockStore;
use winterBootTests\Fixtures\Scheduling\SchedTarget;
use winterBootTests\Fixtures\Scheduling\SchedTestCtx;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 05 §6.4: the executor with a fake clock, an in-memory table and a clock-driven lock store. */
final class ScheduledExecutorTest extends TestCase {
    private ScheduledTaskPoolExecutor $ex;
    private WinterTable $table;
    private SchedTarget $target;
    private FakeClock $clock;
    private ClockLockStore $store;
    private SchedTestCtx $ctx;

    private function setUpExecutor(int $capacity = 50, string $managerBean = 'm'): void {
        $this->target = new SchedTarget();
        $this->clock = new FakeClock();
        $this->store = new ClockLockStore($this->clock);
        $manager = $managerBean === 'local' ? new DefaultLockManager() : new StoreLockManager($this->store);
        $this->ctx = new SchedTestCtx([SchedTarget::class => $this->target], ['m' => $manager, 'local' => $manager]);
        $server = (new \ReflectionClass(WinterServer::class))->newInstanceWithoutConstructor();
        $this->table = ScheduledTaskPoolExecutor::createTable($capacity);
        (new \ReflectionProperty(WinterServer::class, 'scheduledTables'))->setValue($server, [1 => $this->table]);
        $this->ex = (new \ReflectionClass(ScheduledTaskPoolExecutor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))->setValue($this->ex, $server);
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'appCtx'))->setValue($this->ex, $this->ctx);
        $this->ex->setQueueCapacity($capacity);
        $this->ex->setClock($this->clock);
    }

    private function add(Scheduled $s, bool $heartbeat = false, string $manager = 'm', int $at = 1001): ScheduledTaskDefinition {
        $this->clock->setSeconds($at);
        $def = ScheduledTaskDefinition::fromAttribute($this->ex->getRegistry()->nextId(), $s, SchedTarget::class, 'work',
            new SchedulingDefaults(zone: 'UTC', lockManager: $manager, heartbeat: $heartbeat));
        $this->ex->enqueueDefinition($def);
        return $def;
    }

    private function row(): array {
        foreach ($this->table->getTable() as $row) {
            return $row;
        }
        throw new AssertionFailed('no row');
    }

    /** One tick at $now, then let the run coroutines finish (fake clock frozen unless $during moves it). */
    private function tick(float $now, float $wait = 0.05, ?callable $during = null): void {
        $this->clock->setSeconds($now);
        Coroutine\run(function () use ($wait, $during): void {
            $this->ex->executeAll(1);
            if ($during) {
                $during();
            }
            Coroutine::sleep($wait);
        });
    }

    public function testCronNextRunAdvancedAtStart(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/10 * * * * *'));
        $this->assertSame(1010, $this->row()['nextRun'], 'next(now) at enqueue');
        $this->target->sleep = 0.2;
        $seen = null;
        $this->tick(1010, 0.3, function () use (&$seen): void {
            $seen = $this->row();
        });
        $this->assertSame(1020, $seen['nextRun'], 'advanced when the run starts');
        $this->assertSame(1, $seen['inProgress']);
        $row = $this->row();
        $this->assertSame([1, 0, 1, ScheduledRunOutcome::OK->value], [$row['runs'], $row['inProgress'], count($this->target->calls), $row['lastOutcome']]);
        $this->assertSame(1010, $row['lastRun']);
    }

    public function testFixedRateOnePodOnlyEpochGrid(): void {
        $this->assertSame(1010, FireGrid::epochGridFirst(1003, 0, 10));
        $this->assertSame(1010, FireGrid::epochGridFirst(1007, 0, 10));
        $this->assertSame(1020, FireGrid::epochGridFirst(1003, 15, 10));
        $this->assertSame(1010, FireGrid::epochGridFirst(1010, 0, 10), 'a grid point itself');
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedRate: 10, onePodOnly: true), at: 1003);
        $this->assertSame(1010, $this->row()['nextRun']);
        $this->tick(1011);
        $this->assertSame(1020, $this->row()['nextRun'], 'advances on the grid, not from the late start');
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedRate: 10, initialDelay: 15, onePodOnly: true), at: 1003);
        $this->assertSame(1020, $this->row()['nextRun']);
    }

    public function testFixedRateWithoutOnePodOnlyStaysBootRelative(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedRate: 10), at: 1003);
        $this->assertSame(1003, $this->row()['nextRun']);
        $this->tick(1004);
        $this->assertSame(1014, $this->row()['nextRun']);
    }

    public function testOnePodOnlyLateBeyondLeaseCountsAsMissed(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '*/10 * * * * *', missedRun: MissedRun::RUN_ONCE, misfireGraceSeconds: 60, onePodOnly: true));
        $this->assertSame(5, $def->lockAtLeastFor);
        $this->tick(1010 + 5 + 1);
        $row = $this->row();
        $this->assertSame([0, ScheduledRunOutcome::MISSED->value, 1, 1020], [count($this->target->calls), $row['lastOutcome'], $row['skipped'], $row['nextRun']]);
        $this->assertSame([], $this->store->calls, 'no lock attempt for a missed fire');
    }

    public function testOnePodOnlyLateBySubSecondsCountsAsMissed(): void {
        // lockAtLeastFor 1 (minGap 2): a pod 1.5 s late must not read as "1 s late" and run again.
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '*/2 * * * * *', onePodOnly: true));
        $this->assertSame([1, 1002], [$def->lockAtLeastFor, $this->row()['nextRun']]);
        $this->tick(1003.5);
        $row = $this->row();
        $this->assertSame([0, ScheduledRunOutcome::MISSED->value, 1004], [count($this->target->calls), $row['lastOutcome'], $row['nextRun']]);
        $this->assertSame([], $this->store->calls, 'no acquire');
        $this->tick(1004.9);
        $this->assertSame(1, count($this->target->calls), '0.9 s late is within the cap');
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/2 * * * * *', onePodOnly: true, lockAtLeastFor: 0));
        $this->tick(1002.3);
        $this->assertSame(1, count($this->target->calls), 'a cap of 0 still accepts a tick in the fire\'s second');
    }

    public function testMissedSkip(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/10 * * * * *', misfireGraceSeconds: 5));
        $this->tick(1020);
        $row = $this->row();
        $this->assertSame([0, ScheduledRunOutcome::MISSED->value, 1, 1030], [count($this->target->calls), $row['lastOutcome'], $row['skipped'], $row['nextRun']]);
        $this->tick(1030);
        $this->assertSame(1, count($this->target->calls), 'the next fire on time runs');
    }

    public function testMissedRunOnceCoalesces(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/10 * * * * *', missedRun: MissedRun::RUN_ONCE, misfireGraceSeconds: 5));
        $this->tick(1035);
        $row = $this->row();
        $this->assertSame([1, 1040], [count($this->target->calls), $row['nextRun']]);
        $this->tick(1036);
        $this->assertSame(1, count($this->target->calls), 'three missed fires ran once');
    }

    public function testOverlapSkippedAndCounted(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/10 * * * * *'));
        $this->target->sleep = 0.3;
        $this->tick(1010, 0.4, function (): void {
            Coroutine::sleep(0.05);
            $this->clock->setSeconds(1020);
            $this->ex->executeAll(1);
        });
        $row = $this->row();
        $this->assertSame([1, 1, 1030, 1], [count($this->target->calls), $row['skipped'], $row['nextRun'], $row['runs']]);
    }

    public function testOnePodOnlyLockedSkips(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true));
        $this->store->leases[$def->lockName] = ['other-pod', 1_000_000_000];
        $this->tick(1010);
        $row = $this->row();
        $this->assertSame([0, ScheduledRunOutcome::LOCKED->value, 1, 0], [count($this->target->calls), $row['lastOutcome'], $row['lockedOut'], $row['runs']]);
        $this->assertSame(1020, $row['nextRun']);
        $this->assertSame(0, $row['lastRun'], 'a pod that did not run keeps its lastRun');
    }

    public function testLockErrorFailsClosed(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true));
        $this->store->down = true;
        $this->tick(1010);
        $row = $this->row();
        $this->assertSame([0, ScheduledRunOutcome::LOCK_ERROR->value, 0], [count($this->target->calls), $row['lastOutcome'], $row['inProgress']]);
    }

    public function testAtLeastForKeepsLease(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true));
        $this->assertSame(30, $def->lockAtLeastFor);
        $this->tick(1020);
        $this->assertSame(1, count($this->target->calls));
        $this->assertSame(['acquire', 'refresh'], array_column($this->store->calls, 0), 'update(floor(H - now)), no unlock');
        $this->assertSame(30_000, $this->store->calls[1][2]);
        $this->assertSame(1_050_000, $this->store->heldUntilMs($def->lockName), 'held until F + lockAtLeastFor');
    }

    public function testShortHoldRoundsUp(): void {
        // minGap 2 → auto lockAtLeastFor 1: H - now < 1 after any run, yet the lease must be held.
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '*/2 * * * * *', onePodOnly: true));
        $this->assertSame(1, $def->lockAtLeastFor);
        $this->target->sleep = 0.01;
        $this->tick(1002, 0.05, fn() => $this->clock->setMs(1_002_050));
        $this->assertSame(1_003_050, $this->store->heldUntilMs($def->lockName), 'held about 1 s, ending before the next fire (1004)');
    }

    public function testUnlockAfterAtLeast(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true));
        $this->target->sleep = 0.01;
        $this->tick(1020, 0.05, fn() => $this->clock->setSeconds(1055));
        $this->assertSame(['acquire', 'release'], array_column($this->store->calls, 0));
        $this->assertNull($this->store->heldUntilMs($def->lockName));
    }

    public function testFailedRunReleasesOrHoldsLease(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true));
        $this->target->fail = true;
        $this->tick(1020);
        $row = $this->row();
        $this->assertSame([ScheduledRunOutcome::FAILED->value, 1, 1], [$row['lastOutcome'], $row['failures'], $row['runs']]);
        $this->assertSame(1_050_000, $this->store->heldUntilMs($def->lockName));
    }

    public function testLateWinnerHoldCappedBeforeNextFire(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '*/6 * * * * *', onePodOnly: true), at: 1015);
        $this->assertSame([6, 5, 1020], [FireGrid::minGapSeconds($def), $def->lockAtLeastFor, $this->row()['nextRun']]);
        // Starts 2 s late, runs 0.1 s: H = min(F + 5, N - 1) = 1025, not 1022 + 5.
        $this->target->sleep = 0.01;
        $this->tick(1022, 0.05, fn() => $this->clock->setMs(1_022_100));
        $until = $this->store->heldUntilMs($def->lockName);
        $this->assertSame(1_025_100, $until, 'held to about H = N - 1 (ceil(2.9) s from 1022.1), not to 1022 + 5');
        $this->assertTrue($until < 1_026_000, 'never into the next fire');
        $other = (new StoreLockManager($this->store))->provideLock($def->lockName, 600);
        $this->clock->setSeconds(1026);
        $this->assertTrue($other->tryLock(0), 'the next fire is free for another pod');
    }

    public function testHoldCappedOnDstGapDay(): void {
        $this->setUpExecutor();
        $at = (new \DateTimeImmutable('2026-03-08T06:59:00Z'))->getTimestamp();
        $this->clock->setSeconds($at);
        $def = ScheduledTaskDefinition::fromAttribute(1, new Scheduled(cron: '30 2,3 * * *', zone: 'America/New_York',
            onePodOnly: true, lockAtMostFor: 3600), SchedTarget::class, 'work', new SchedulingDefaults(lockManager: 'm', heartbeat: false));
        $this->ex->enqueueDefinition($def);
        $fire = (new \DateTimeImmutable('2026-03-08T03:00:00-04:00'))->getTimestamp();
        $next = (new \DateTimeImmutable('2026-03-08T03:30:00-04:00'))->getTimestamp();
        $this->assertSame([1800, $fire], [$def->lockAtLeastFor, $this->row()['nextRun']]);
        $this->tick($fire);
        $this->assertSame($next, $this->row()['nextRun']);
        $this->assertSame(($next - 1) * 1000, $this->store->heldUntilMs($def->lockName), 'the 03:00 lease ends before the 03:30 fire');
    }

    public function testHeartbeatExtendsLeaseWhileRunning(): void {
        $this->setUpExecutor();
        $def = $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true, lockAtMostFor: 3), heartbeat: true);
        $this->target->sleep = 2.3;
        $this->tick(1020, 2.5);
        $refreshes = array_filter($this->store->calls, fn($c) => $c[0] === 'refresh');
        $this->assertTrue(count($refreshes) >= 3, 'two heartbeats (every 1 s) plus the final hold: ' . count($refreshes));
        $this->assertSame(1, count($this->target->calls));
        $this->assertSame(2, $def->lockAtLeastFor);
    }

    public function testNonDistributedManagerRejected(): void {
        $this->setUpExecutor(managerBean: 'local');
        $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true), manager: 'local');
        try {
            $this->ex->validateLockManagers(1);
            throw new AssertionFailed('expected a SchedulingTaskException');
        } catch (SchedulingTaskException $e) {
            $this->assertSame(CronError::LOCK_MANAGER_NOT_DISTRIBUTED, $e->getWinterErrorCode());
        }
        $this->setUpExecutor();
        $this->add(new Scheduled(cron: '0 * * * * *', onePodOnly: true));
        $this->ex->validateLockManagers(1);
        $this->assertSame([], $this->store->calls, 'no store I/O for the check');
    }

    public function testStaleInProgressResetOnStart(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedDelay: 5));
        foreach ($this->table->getTable() as $id => $row) {
            $this->table->getTable()->put($id, ['inProgress' => 1]);
        }
        $this->assertSame(1, $this->ex->resetInProgress(1));
        $this->assertSame(0, $this->row()['inProgress']);
        $this->tick(1001);
        $this->assertSame(1, count($this->target->calls), 'the stuck task runs again');
    }

    public function testTableFullThrowsAtEnqueue(): void {
        $this->setUpExecutor(capacity: 2);
        $this->add(new Scheduled(fixedDelay: 5));
        $this->add(new Scheduled(fixedRate: 5));
        try {
            $this->add(new Scheduled(cron: '@daily'));
            throw new AssertionFailed('expected a SchedulingTaskException');
        } catch (SchedulingTaskException $e) {
            $this->assertSame(CronError::QUEUE_CAPACITY_EXCEEDED, $e->getWinterErrorCode());
            $this->assertTrue(str_contains($e->getMessage(), 'winter.task.scheduling.queueCapacity'), $e->getMessage());
        }
        $this->assertSame(2, count($this->table->getTable()));
        $this->assertTrue(ScheduledTaskPoolExecutor::createTable(50)->getTable()->getMemorySize() > 0);
    }

    public function testDrainWaitsThenAbandons(): void {
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedDelay: 5));
        $this->target->sleep = 0.3;
        $abandoned = null;
        $this->tick(1001, 0.4, function () use (&$abandoned): void {
            $abandoned = $this->ex->drain(1.0);
        });
        $this->assertSame([0, true], [$abandoned, $this->ex->isStopping()]);
        $this->setUpExecutor();
        $this->add(new Scheduled(fixedDelay: 5));
        $this->target->sleep = 0.6;
        $this->tick(1001, 0.7, function () use (&$abandoned): void {
            $abandoned = $this->ex->drain(0.2);
        });
        $this->assertSame(1, $abandoned);
        $this->tick(1001);
        $this->assertSame(1, count($this->target->calls), 'no new run once stopping');
    }
}
