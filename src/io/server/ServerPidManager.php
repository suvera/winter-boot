<?php
declare(strict_types=1);

namespace dev\winterframework\io\server;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\io\shm\ShmTable;
use dev\winterframework\util\log\Wlf4p;
use Swoole\Process;

class ServerPidManager {
    use Wlf4p;

    private ShmTable $pidTable;
    // Singleton instance for static callbacks
    protected static ?self $instance = null;
    protected static bool $processSignalsRegistered = false;
    /** Scheduler processes drain for this long on a stop (README P11); 0 = no scheduler. */
    private int $schedulerGraceSeconds = 0;
    private int $relayGraceSeconds = 0;

    public function __construct(
        protected ApplicationContext $ctx
    ) {
        $this->pidTable = new ShmTable(
            1024,
            [
                ['pid', ShmTable::TYPE_INT],
                ['type', ShmTable::TYPE_INT]
            ]
        );
        self::$instance = $this;
    }

    public function getPidTable(): ShmTable {
        return $this->pidTable;
    }

    public function addPid(string $id, int $pid, int $psType): void {
        $this->pidTable[$id] = ['pid' => $pid, 'type' => $psType];
    }

    public function setSchedulerGraceSeconds(int $seconds): void {
        $this->schedulerGraceSeconds = max(0, $seconds);
    }

    /** 2.4+: outbox relays finish in-flight deliveries for up to this long. */
    public function setRelayGraceSeconds(int $seconds): void {
        $this->relayGraceSeconds = max(0, $seconds);
    }

    /**
     * After the SIGTERMs: 500 ms for every process as before, and up to
     * shutdownGraceSeconds + 1 for scheduler processes still draining
     * (polled every 100 ms, so it returns as soon as they exit).
     */
    protected function waitForStop(int $myPid): void {
        usleep(500000);
        $grace = max($this->schedulerGraceSeconds, $this->relayGraceSeconds);
        if ($grace <= 0) {
            return;
        }
        $pids = [];
        foreach ($this->pidTable as $id => $data) {
            $pid = intval($data['pid']);
            $id = (string)$id;
            $draining = ($this->schedulerGraceSeconds > 0 && str_starts_with($id, 'sched-'))
                || ($this->relayGraceSeconds > 0 && str_starts_with($id, 'relay-'));
            if ($draining && $pid > 0 && $pid != $myPid) {
                $pids[] = $pid;
            }
        }
        $deadline = microtime(true) + $grace + 0.5;
        while ($pids && microtime(true) < $deadline) {
            $pids = array_values(array_filter($pids, fn(int $pid) => self::isAlive($pid)));
            if ($pids) {
                usleep(100000);
            }
        }
    }

    private static function isAlive(int $pid): bool {
        if (!@Process::kill($pid, 0)) {
            return false;
        }
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        return !is_string($stat) || !preg_match('/^\d+ \(.*\) Z/', $stat);
    }

    /** Gracefully kill all managed processes */
    public function killAll(bool $killSelf = true): void {
        $myPid = getmypid();
        $masterPid = 0;
        if (isset($this->pidTable['master'])) {
            $masterPid = intval($this->pidTable['master']['pid']);
            if ($masterPid > 0) {
                Process::kill($masterPid, SIGTERM);
            }
        }
        if (isset($this->pidTable['manager'])) {
            $pid = intval($this->pidTable['manager']['pid']);
            if ($pid > 0 && $pid != $myPid) {
                self::logInfo("Stopping Manager ($pid)");
                Process::kill($pid, SIGKILL);
            }
        }
        foreach ($this->pidTable as $id => $data) {
            $pid = intval($data['pid']);
            if ($myPid != $pid && $id != 'master' && $pid > 0) {
                self::logInfo("Stopping worker ($id, $pid)");
                Process::kill($pid, SIGTERM);
            }
        }
        $this->waitForStop($myPid);
        foreach ($this->pidTable as $id => $data) {
            $pid = intval($data['pid']);
            if ($myPid != $pid && $id != 'master' && $pid > 0) {
                self::logInfo("Stopping worker ($id, $pid)");
                @Process::kill($pid, SIGKILL);
            }
            unset($this->pidTable[$id]);
        }
        if ($masterPid > 0) {
            self::logInfo("Stopping MASTER ($masterPid)");
            @Process::kill($masterPid, SIGKILL);
            if (function_exists('posix_kill')) {
                @posix_kill(-$masterPid, SIGKILL);
            }
        }
        if ($killSelf) {
            self::logInfo("Stopping self ($myPid)");
            if (function_exists('posix_kill')) {
                @posix_kill($myPid, SIGKILL);
            }
            exit(1);
        }
    }

    // Static signal handling
    public static function onProcessSignal(int $signal): void {
        if (self::$instance !== null) {
            self::$instance->killAll();
        }
        exit(0);
    }

    public static function registerProcessSignals(): void {
        if (self::$processSignalsRegistered) {
            return;
        }
        // Only register SIGINT (Ctrl+C). SIGTERM is already owned by Swoole internally.
        if (class_exists('Swoole\\Process')) {
            Process::signal(SIGINT, fn(int $s) => self::onProcessSignal($s));
        }
        self::$processSignalsRegistered = true;
    }
}