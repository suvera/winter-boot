<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/scheduling/SchedulingFixtures.php';

use dev\winterframework\actuator\DefaultActuatorController;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\ScheduledTaskPoolExecutor;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\test\FakeClock;
use winterBootTests\Fixtures\Scheduling\SchedTarget;
use winterBootTests\Fixtures\Scheduling\SchedTestCtx;
use winterBootTests\Support\TestCase;

/** Doc 05 §7.2 item 5: the scheduledtasks endpoint answered {} before 2.4. */
final class ActuatorScheduledTasksTest extends TestCase {

    private function executor(): ScheduledTaskPoolExecutor {
        $server = (new \ReflectionClass(WinterServer::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(WinterServer::class, 'scheduledTables'))->setValue($server, [1 => ScheduledTaskPoolExecutor::createTable(50)]);
        $ex = (new \ReflectionClass(ScheduledTaskPoolExecutor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))->setValue($ex, $server);
        (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'appCtx'))->setValue($ex, new SchedTestCtx());
        $ex->setClock(new FakeClock(1_765_000_000_000));
        return $ex;
    }

    private static function tables(ScheduledTaskPoolExecutor $ex): array {
        return (new \ReflectionProperty(ScheduledTaskPoolExecutor::class, 'server'))->getValue($ex)->getScheduledTables();
    }

    public function testListsRowsFromWinterTable(): void {
        $ex = $this->executor();
        $ex->enqueue(SchedTarget::class, 'work', ['fixedDelay' => 20, 'initialDelay' => 10]);
        $ex->enqueue(SchedTarget::class, 'other', ['fixedRate' => 5]);
        $body = DefaultActuatorController::scheduledTasksBody(self::tables($ex), $ex->getRegistry());
        $this->assertSame(['fixedDelay', 'fixedRate'], array_keys($body));
        $row = $body['fixedDelay'][0];
        $this->assertSame(['target' => SchedTarget::class, 'method' => 'work'], $row['runnable']);
        $this->assertSame([20, 1_765_000_010, 0, 0, 1], [$row['interval'], $row['nextRun'], $row['runs'], $row['inProgress'], $row['workerId']]);
        foreach (['initialDelay', 'lastRun', 'id', 'lastOutcome', 'failures', 'skipped'] as $key) {
            $this->assertTrue(array_key_exists($key, $row), $key);
        }
        $this->assertSame(5, $body['fixedRate'][0]['interval']);
        // Without the registry bean (e.g. an app that never built one) rows still list.
        $this->assertSame(2, count(DefaultActuatorController::scheduledTasksBody(self::tables($ex), null)));
    }

    public function testCronBucketShape(): void {
        $ex = $this->executor();
        $def = ScheduledTaskDefinition::fromAttribute(1, new Scheduled(cron: '0 2 * * *', zone: 'Europe/Berlin', onePodOnly: true),
            SchedTarget::class, 'work', new SchedulingDefaults(lockManager: 'dbLockManager'));
        $ex->enqueueDefinition($def);
        $row = DefaultActuatorController::scheduledTasksBody(self::tables($ex), $ex->getRegistry())['cron'][0];
        $this->assertSame('0 0 2 * * *', $row['expression']);
        $this->assertSame('Europe/Berlin', $row['zone']);
        $this->assertSame('2025-12-07T02:00:00+01:00', $row['nextRunAt']);
        $this->assertSame(true, $row['onePodOnly']);
        $this->assertSame('scheduled:winterBootTests.Fixtures.Scheduling.SchedTarget::work', $row['lockName']);
        $this->assertSame('dbLockManager', $row['lockManager']);
        $this->assertSame(SchedTarget::class . '::work', $row['name']);
        $this->assertFalse(isset($row['interval']));
        $json = json_encode($row);
        $this->assertFalse(str_contains($json, 'owner') || str_contains($json, 'dsn'), $json);
    }
}
