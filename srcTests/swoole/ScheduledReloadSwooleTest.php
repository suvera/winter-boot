<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

require_once __DIR__ . '/support/FixtureServer.php';

use dev\winterframework\pdbc\datasource\DataSourceConfig;
use dev\winterframework\pdbc\lock\PdoLockManager;
use dev\winterframework\pdbc\pdo\PdoDataSource;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 05 §8 / README P11: what a reload or a stop does to a running
 * scheduled task, on the real fixture app (srcTests/fixtures/schedapp,
 * server worker_num 2, max_wait_time 3). The job writes start / end /
 * finally lines to a marker file.
 */
final class ScheduledReloadSwooleTest extends TestCase {
    private string $marker;
    private string $lockDb;

    private function server(int $sleep, string $extraScheduling = '', string $lockedCron = '-'): FixtureServer {
        $this->marker = sys_get_temp_dir() . '/wb-sched-' . getmypid() . '-' . mt_rand();
        $this->lockDb = $this->marker . '.sqlite';
        @unlink($this->marker);
        $yaml = "    schedtest:\n        marker: {$this->marker}\n        sleep: $sleep\n        delay: 600\n        lockedCron: \"$lockedCron\"\n"
            . "        lockdb: {$this->lockDb}\n    task:\n        scheduling:\n            poolSize: 1\n$extraScheduling";
        $server = "    max_wait_time: 3\nmanagement:\n    endpoints:\n        enabled: true\n    endpoint:\n"
            . "        scheduledtasks:\n            enabled: true";
        return (new FixtureServer($server, $yaml, 2, 'winterBootTests\\fixtures\\schedapp\\SchedFixtureApp'))->start();
    }

    private function marks(): string {
        return (string)@file_get_contents($this->marker);
    }

    private function waitFor(string $mark, float $timeout = 10): int {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            if (preg_match('/^' . $mark . ' (\d+)/m', $this->marks(), $m)) {
                return (int)$m[1];
            }
            usleep(50000);
        }
        throw new AssertionFailed("no '$mark' mark within {$timeout}s: " . $this->marks());
    }

    private static function alive(int $pid): bool {
        if ($pid <= 0 || !posix_kill($pid, 0)) {
            return false;
        }
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        return !is_string($stat) || !preg_match('/^\d+ \(.*\) Z/', $stat);
    }

    private static function waitGone(int $pid, float $timeout): float {
        $t0 = microtime(true);
        while (self::alive($pid) && microtime(true) - $t0 < $timeout) {
            usleep(50000);
        }
        return microtime(true) - $t0;
    }

    private static function recordedMaster(FixtureServer $s): int {
        if (!preg_match('/Http server started on [^,]+, pid:(\d+)/', $s->log(), $m)) {
            throw new AssertionFailed('no master pid in the log');
        }
        return (int)$m[1];
    }

    private function finish(FixtureServer $s, int $sched): void {
        $s->stop();
        if (self::alive($sched)) {
            posix_kill($sched, SIGKILL);
        }
        @unlink($this->marker);
        @unlink($this->lockDb);
    }

    /** The endpoint answered {} before 2.4: WinterTable was iterated, not its rows. */
    public function testScheduledTasksEndpointListsTasks(): void {
        $s = $this->server(1, '', '*/2 * * * * *');
        $sched = $this->waitFor('start');
        try {
            $this->waitFor('lfinally', 8);
            $body = json_decode($s->http('GET', '/scheduledtasks')['body'], true);
            $this->assertSame(['target' => 'winterBootTests\\fixtures\\schedapp\\SchedFixtureJobs', 'method' => 'slow'],
                $body['fixedDelay'][0]['runnable'] ?? null, json_encode($body));
            $this->assertSame(600, $body['fixedDelay'][0]['interval']);
            $cron = $body['cron'][0] ?? [];
            $this->assertSame(['*/2 * * * * *', 'UTC', true, 'schedtest:locked', 'schedLockManager'],
                [$cron['expression'] ?? null, $cron['zone'] ?? null, $cron['onePodOnly'] ?? null, $cron['lockName'] ?? null, $cron['lockManager'] ?? null]);
            $this->assertTrue(($cron['runs'] ?? 0) >= 1 && $cron['lastOutcome'] === 'ok', json_encode($cron));
        } finally {
            $this->finish($s, $sched);
        }
    }

    /** Guard test (probe P1-R): passes before 2.4 too. */
    public function testReloadDoesNotRestartSchedulerProcess(): void {
        $s = $this->server(3);
        $sched = $this->waitFor('start');
        try {
            $s->signal(SIGUSR1);
            $this->waitFor('finally', 8);
            $this->assertTrue(self::alive($sched), 'same scheduler pid after the reload');
            $this->assertTrue(str_contains($this->marks(), "end $sched"), 'the running task finished: ' . $this->marks());
        } finally {
            $this->finish($s, $sched);
        }
    }

    /** Path (a): SIGTERM to the manager. Before 2.4 the process died as soon as its SIGTERM came. */
    public function testSigtermToManagerDrainsRunningTask(): void {
        $s = $this->server(4);
        $sched = $this->waitFor('start');
        try {
            $s->signal(SIGTERM);
            self::waitGone($sched, 10);
            $this->assertTrue(str_contains($this->marks(), "end $sched") && str_contains($this->marks(), "finally $sched"),
                'the task finished and its finally ran: ' . $this->marks());
            $log = $s->log();
            $this->assertTrue(str_contains($log, 'sch-worker-1 stopped'), 'run() returned after the drain');
            $this->assertFalse(str_contains($log, 'exited unexpectedly'), 'no shutdown from the scheduler');
        } finally {
            $this->finish($s, $sched);
        }
    }

    public function testSignalHandlerCanSleepAndNeverExits(): void {
        $s = $this->server(1);
        $sched = $this->waitFor('start');
        try {
            $this->waitFor('finally');
            $s->signal(SIGTERM);
            self::waitGone($sched, 10);
            $log = $s->log();
            $this->assertTrue(str_contains($log, 'Process sched-1 stopping on signal 15'), 'the handler ran');
            $this->assertTrue(str_contains($log, 'sch-worker-1 stopped'), 'run() returned');
            $this->assertFalse(str_contains($log, 'ExitException'), 'never exit() inside a coroutine');
        } finally {
            $this->finish($s, $sched);
        }
    }

    public function testTaskBeyondGraceKeepsLease(): void {
        $s = $this->server(8, "            shutdownGraceSeconds: 1\n", '*/2 * * * * *');
        $sched = $this->waitFor('lstart');
        try {
            $s->signal(SIGTERM);
            self::waitGone($sched, 12);
            $this->assertFalse(str_contains($this->marks(), 'lfinally'), 'killed mid-run: ' . $this->marks());
            $this->assertTrue(str_contains($s->log(), 'abandoned 1 running task(s)') || str_contains($s->log(), 'abandoned 2 running task(s)'),
                'the drain gave up after the grace');
            $config = new DataSourceConfig();
            $config->setName('check');
            $config->setUrl('sqlite:' . $this->lockDb);
            $lock = (new PdoLockManager(new PdoDataSource($config)))->provideLock('schedtest:locked', 5);
            $this->assertFalse($lock->tryLock(0), 'the lease is kept until lockAtMostFor (30 s), never released early');
        } finally {
            $this->finish($s, $sched);
        }
    }

    /** Path (b): WinterServer::shutdown() → killAll() waits for the scheduler. Before 2.4 it SIGKILLed after 500 ms. */
    public function testKillAllWaitsForSchedulerProcess(): void {
        foreach (['sigint-master', 'worker-shutdown'] as $trigger) {
            $s = $this->server(2);
            $sched = $this->waitFor('start');
            try {
                if ($trigger === 'sigint-master') {
                    posix_kill(self::recordedMaster($s), SIGINT);
                } else {
                    $s->http('GET', '/sched/shutdown');
                }
                self::waitGone($sched, 10);
                $this->assertTrue(str_contains($this->marks(), "finally $sched"), "$trigger: the task's finally ran: " . $this->marks());
            } finally {
                $this->finish($s, $sched);
            }
        }
    }

    /** Guard test (probe P2-TERM): in BASE mode $server->master_pid is worker 0. */
    public function testSigtermToRecordedMasterOnlyRestartsWorker(): void {
        $s = $this->server(2);
        $sched = $this->waitFor('start');
        try {
            posix_kill(self::recordedMaster($s), SIGTERM);
            usleep(800000);
            $this->assertTrue(self::alive($sched), 'scheduler pid unchanged');
            $this->assertTrue($s->isRunning(), 'server still running');
            $this->waitFor('finally', 5);
        } finally {
            $this->finish($s, $sched);
        }
    }
}
