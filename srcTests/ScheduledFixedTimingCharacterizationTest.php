<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/scheduling/SchedulingFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\context\WinterTable;
use dev\winterframework\io\shm\ShmTable;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;
use Swoole\Atomic;
use Swoole\Coroutine;
use winterBootTests\Fixtures\Scheduling\SchedTarget;
use winterBootTests\Support\TestCase;

/**
 * Characterization of fixed-delay / fixed-rate scheduling as it behaves
 * before design 05 (written green on c7a6677): boot-relative nextRun,
 * initialDelay, rate advanced at start, delay advanced after the run,
 * and the WB-006 overlap skip. Design 05 must keep all of it.
 */
final class ScheduledFixedTimingCharacterizationTest extends TestCase {

    /** @return array{0: ScheduledTaskPoolExecutor, 1: WinterTable, 2: SchedTarget} */
    private function executor(): array {
        $target = new SchedTarget();
        $server = (new \ReflectionClass(WinterServer::class))->newInstanceWithoutConstructor();
        $cols = [
            ['className', ShmTable::TYPE_STRING, 128], ['methodName', ShmTable::TYPE_STRING, 64],
            ['nextRun', ShmTable::TYPE_INT], ['fixedDelay', ShmTable::TYPE_INT], ['fixedRate', ShmTable::TYPE_INT],
            ['initialDelay', ShmTable::TYPE_INT], ['inProgress', ShmTable::TYPE_INT], ['lastRun', ShmTable::TYPE_INT],
        ];
        $table = new WinterTable(new ShmTable(64, $cols), new Atomic(1));
        (new \ReflectionProperty(WinterServer::class, 'scheduledTables'))->setValue($server, [1 => $table]);
        $ex = (new \ReflectionClass(ScheduledTaskPoolExecutor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))->setValue($ex, $server);
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'appCtx'))->setValue($ex, new McpTestCtx([SchedTarget::class => $target]));
        return [$ex, $table, $target];
    }

    private function rows(WinterTable $t): array {
        $out = [];
        foreach ($t->getTable() as $id => $row) {
            $out[$id] = $row;
        }
        return $out;
    }

    public function testEnqueueBootRelativeWithInitialDelay(): void {
        [$ex, $t] = $this->executor();
        $now = time();
        $ex->enqueue(SchedTarget::class, 'work', ['fixedDelay' => 5, 'fixedRate' => 0, 'initialDelay' => 0]);
        $ex->enqueue(SchedTarget::class, 'other', ['fixedDelay' => 0, 'fixedRate' => 7, 'initialDelay' => 30]);
        $rows = array_values($this->rows($t));
        $this->assertSame(2, count($rows));
        $this->assertTrue(abs($rows[0]['nextRun'] - $now) <= 1, 'due now');
        $this->assertTrue(abs($rows[1]['nextRun'] - ($now + 30)) <= 1, 'initialDelay');
        $this->assertSame(0, $rows[0]['inProgress']);
    }

    public function testFixedRateAdvancesAtStartAndDelayAfterRun(): void {
        [$ex, $t, $target] = $this->executor();
        $ex->enqueue(SchedTarget::class, 'work', ['fixedDelay' => 0, 'fixedRate' => 10, 'initialDelay' => 0]);
        $ex->enqueue(SchedTarget::class, 'other', ['fixedDelay' => 4, 'fixedRate' => 0, 'initialDelay' => 0]);
        $target->sleep = 0.05;
        $now = time();
        Coroutine\run(function () use ($ex): void {
            $ex->executeAll(1);
            Coroutine::sleep(0.2);
        });
        $this->assertSame(2, count($target->calls));
        foreach ($this->rows($t) as $row) {
            $this->assertSame(0, $row['inProgress'], $row['methodName']);
            $step = $row['fixedRate'] ?: $row['fixedDelay'];
            $this->assertTrue(abs($row['nextRun'] - ($now + $step)) <= 1, $row['methodName'] . ' next ' . $row['nextRun']);
            $this->assertTrue(abs($row['lastRun'] - $now) <= 1, $row['methodName'] . ' lastRun');
        }
    }

    public function testNotDueAndInProgressSkipped(): void {
        [$ex, $t, $target] = $this->executor();
        $ex->enqueue(SchedTarget::class, 'work', ['fixedDelay' => 0, 'fixedRate' => 1, 'initialDelay' => 0]);
        $ex->enqueue(SchedTarget::class, 'other', ['fixedDelay' => 3, 'fixedRate' => 0, 'initialDelay' => 60]);
        $target->sleep = 0.5;
        Coroutine\run(function () use ($ex, $t): void {
            $ex->executeAll(1);                // starts work (0.5 s), other not due
            Coroutine::sleep(0.05);
            foreach ($t->getTable() as $id => $row) {
                if ($row['methodName'] === 'work') {
                    $t->getTable()->put($id, ['nextRun' => 0]);   // due again while running
                }
            }
            $ex->executeAll(1);                // work due again but in progress: skipped
            Coroutine::sleep(0.6);
        });
        $this->assertSame(1, count($target->calls), 'overlap skipped, not-due skipped');
    }

    public function testFailingTaskLoggedAndRescheduled(): void {
        [$ex, $t, $target] = $this->executor();
        $ex->enqueue(SchedTarget::class, 'work', ['fixedDelay' => 2, 'fixedRate' => 0, 'initialDelay' => 0]);
        $target->fail = true;
        $now = time();
        Coroutine\run(fn() => $ex->executeAll(1));
        $row = array_values($this->rows($t))[0];
        $this->assertSame(0, $row['inProgress']);
        $this->assertTrue(abs($row['nextRun'] - ($now + 2)) <= 1);
    }
}
