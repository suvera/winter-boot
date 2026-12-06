<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\context\WinterTable;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\SchedulingTaskException;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\io\shm\ShmTable;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Value;
use dev\winterframework\task\TaskPoolExecutor;
use dev\winterframework\task\TaskPoolExecutorTrait;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SystemClock;
use Swoole\Atomic;
use Swoole\Coroutine;
use Throwable;

#[Component]
class ScheduledTaskPoolExecutor implements TaskPoolExecutor {
    use Wlf4p;
    use TaskPoolExecutorTrait;

    public const string METRIC_RUNS = 'scheduled_task_runs';
    public const string METRIC_DURATION = 'scheduled_task_duration_seconds';
    public const string METRIC_LATENESS = 'scheduled_task_lateness_seconds';
    public const string METRIC_LOCK_LOST = 'scheduled_task_lock_lost';

    /** Shared-table columns: small ints only; the definition lives in ScheduledTaskRegistry. */
    public const array TABLE_COLUMNS = [
        ['className', ShmTable::TYPE_STRING, 128],
        ['methodName', ShmTable::TYPE_STRING, 64],
        ['nextRun', ShmTable::TYPE_INT],
        ['fixedDelay', ShmTable::TYPE_INT],
        ['fixedRate', ShmTable::TYPE_INT],
        ['initialDelay', ShmTable::TYPE_INT],
        ['inProgress', ShmTable::TYPE_INT],
        ['lastRun', ShmTable::TYPE_INT],
        // ---- 2.4 ----
        ['kind', ShmTable::TYPE_INT],
        ['taskId', ShmTable::TYPE_INT],
        ['lastDurationMs', ShmTable::TYPE_INT],
        ['lastOutcome', ShmTable::TYPE_INT],
        ['runs', ShmTable::TYPE_INT],
        ['failures', ShmTable::TYPE_INT],
        ['skipped', ShmTable::TYPE_INT],
        ['lockedOut', ShmTable::TYPE_INT],
        ['startedAt', ShmTable::TYPE_INT],
    ];

    #[Value('${winter.task.scheduling.poolSize}')]
    private int $poolSize = 1;

    #[Value('${winter.task.scheduling.queueCapacity}')]
    private int $queueCapacity = 50;

    #[Autowired]
    private WinterServer $server;

    #[Autowired]
    private ApplicationContext $appCtx;

    private ?ScheduledTaskRegistry $registry = null;
    private ?SchedulingDefaults $defaults = null;
    private ?Clock $clock = null;
    private ?ScheduledLockRunner $lockRunner = null;

    /** Runs in flight in this (scheduler) process: graceful shutdown waits for them. */
    private int $running = 0;
    private bool $stopping = false;

    /**
     * A shared table sized with headroom: Swoole\Table refuses inserts below
     * its nominal size on hash conflicts, so queueCapacity stays the logical
     * limit, enforced by enqueue().
     */
    public static function createTable(int $queueCapacity): WinterTable {
        return new WinterTable(
            new ShmTable(max(64, (int)ceil($queueCapacity / 0.65)), self::TABLE_COLUMNS),
            new Atomic(1)
        );
    }

    public function getRegistry(): ScheduledTaskRegistry {
        return $this->registry ??= new ScheduledTaskRegistry();
    }

    public function setRegistry(ScheduledTaskRegistry $registry): void {
        $this->registry = $registry;
    }

    public function getDefaults(): SchedulingDefaults {
        return $this->defaults ??= new SchedulingDefaults();
    }

    public function setDefaults(SchedulingDefaults $defaults): void {
        $this->defaults = $defaults;
    }

    public function setClock(Clock $clock): void {
        $this->clock = $clock;
        $this->lockRunner = null;
    }

    private function clock(): Clock {
        return $this->clock ??= new SystemClock();
    }

    private function now(): int {
        return intdiv($this->clock()->nowMs(), 1000);
    }

    public function getLockRunner(): ScheduledLockRunner {
        return $this->lockRunner ??= new ScheduledLockRunner($this->appCtx, $this->clock(), function (string $task): void {
            $this->metric(fn(PrometheusMetricRegistry $m) => $m->incr(self::METRIC_LOCK_LOST, ['task' => $task]));
        });
    }

    public function setLockRunner(ScheduledLockRunner $runner): void {
        $this->lockRunner = $runner;
    }

    /** Before 2.4: fixed timings from an args array. Kept for callers of the TaskPoolExecutor contract. */
    public function enqueue(string $className, string $methodName, ?array $args = null) {
        $def = ScheduledTaskDefinition::fixed($this->getRegistry()->nextId(), $className, $methodName,
            (int)($args['fixedDelay'] ?? 0), (int)($args['fixedRate'] ?? 0), (int)($args['initialDelay'] ?? 0));
        $this->enqueueDefinition($def);
    }

    public function enqueueDefinition(ScheduledTaskDefinition $def): void {
        $tables = $this->server->getScheduledTables();
        $workerId = $this->findAvailableWorker($tables);

        if ($workerId == null) {
            self::logInfo("No Scheduling worker found!");
            return;
        }
        if (!isset($tables[$workerId])) {
            throw new SchedulingTaskException('Could not find Shared Table for Scheduling worker ' . $workerId)
                ->withWinterErrorCode(CronError::SCHEDULER_TABLE_MISSING);
        }
        /** @var WinterTable $table */
        $table = $tables[$workerId];
        if (count($table->getTable()) >= $this->queueCapacity) {
            throw new SchedulingTaskException("Scheduled task '{$def->name}' does not fit: "
                . "winter.task.scheduling.queueCapacity ({$this->queueCapacity}) is reached on scheduler $workerId")
                ->withWinterErrorCode(CronError::QUEUE_CAPACITY_EXCEEDED);
        }
        $this->getRegistry()->add($def);
        $nextRun = $def->firstRun($this->now());

        $id = $table->insert([
            'className' => $def->className,
            'methodName' => $def->methodName,
            'nextRun' => $nextRun,
            'fixedDelay' => $def->fixedDelay,
            'fixedRate' => $def->fixedRate,
            'initialDelay' => $def->initialDelay,
            'inProgress' => 0,
            'lastRun' => 0,
            'kind' => $def->kind,
            'taskId' => $def->id,
            'lastDurationMs' => 0,
            'lastOutcome' => 0,
            'runs' => 0,
            'failures' => 0,
            'skipped' => 0,
            'lockedOut' => 0,
            'startedAt' => 0,
        ]);
        if (!$table->getTable()->exists($id)) {
            throw new SchedulingTaskException("Scheduled task '{$def->name}' does not fit in the shared schedule "
                . "table; lower winter.task.scheduling.queueCapacity or raise poolSize")
                ->withWinterErrorCode(CronError::QUEUE_CAPACITY_EXCEEDED);
        }

        $line = "Scheduled Task '$id' enqueued {$def->className}::{$def->methodName}";
        if ($def->isCron()) {
            $at = (new \DateTimeImmutable('@' . $nextRun))->setTimezone($def->zone)->format(DATE_ATOM);
            $line .= ' ' . $def->triggerText() . ", next $at";
        } else if ($def->onePodOnly) {
            $line .= ' ' . $def->triggerText();
        }
        if ($def->onePodOnly) {
            $line .= " onePodOnly (lock '{$def->lockName}' via '{$def->lockManager}')";
        }
        self::logInfo($line);
    }

    /** Scheduler-process start: a leftover inProgress means the previous incarnation died mid-run. */
    public function resetInProgress(int $workerId): int {
        $table = $this->server->getScheduledTable($workerId)?->getTable();
        $reset = 0;
        if ($table === null) {
            return 0;
        }
        foreach ($table as $id => $row) {
            if (!empty($row['inProgress'])) {
                $table->put($id, ['inProgress' => 0]);
                $reset++;
            }
        }
        if ($reset > 0) {
            self::logWarning("Scheduler $workerId reset $reset task(s) left in progress by a previous scheduler process");
        }
        return $reset;
    }

    /** First tick: every onePodOnly task of this process needs a distributed lock manager. */
    public function validateLockManagers(int $workerId): void {
        $table = $this->server->getScheduledTable($workerId)?->getTable();
        foreach ($table ?? [] as $row) {
            $def = $this->getRegistry()->get((int)$row['taskId']);
            if ($def !== null && $def->onePodOnly) {
                $this->getLockRunner()->assertDistributed($def);
            }
        }
    }

    private function definitionOf(array $row): ScheduledTaskDefinition {
        return $this->getRegistry()->get((int)($row['taskId'] ?? 0))
            ?? ScheduledTaskDefinition::fixed(0, $row['className'], $row['methodName'],
                (int)$row['fixedDelay'], (int)$row['fixedRate'], (int)$row['initialDelay']);
    }

    public function executeAll(int $workerId) {
        if ($this->stopping) {
            return;
        }
        $table = $this->server->getScheduledTable($workerId);
        $appCtx = $this->appCtx;

        $database = $table->getTable();
        foreach ($database as $id => $row) {
            $nowMs = $this->clock()->nowMs();
            $now = intdiv($nowMs, 1000);
            if ($row['nextRun'] > $now) {
                continue;
            }
            $def = $this->definitionOf($row);
            $fire = (int)$row['nextRun'];
            $shared = $def->hasSharedGrid();

            if ($shared) {
                // onePodOnly: a fire later than the lease hold may have run on another pod already.
                $grace = $def->onePodOnly ? min($def->misfireGraceSeconds, $def->lockAtLeastFor) : $def->misfireGraceSeconds;
                // Milliseconds, so a pod 1.5 s late does not pass a 1 s cap; a
                // fire within its own second is never late (a 200 ms tick
                // always starts a little after it, even with a cap of 0).
                $lateMs = $nowMs - $fire * 1000;
                $late = round($lateMs / 1000, 1);
                if ($lateMs > max($grace * 1000, 999) && ($def->onePodOnly || $def->missedRun === MissedRun::SKIP)) {
                    $database->put($id, [
                        'nextRun' => $def->nextAfterNow($fire, $now),
                        'skipped' => (int)$row['skipped'] + 1,
                        'lastOutcome' => ScheduledRunOutcome::MISSED->value,
                    ]);
                    $this->countRun($def, ScheduledRunOutcome::MISSED);
                    self::logInfo("Scheduled task '{$def->name}' missed a fire ({$late}s late)");
                    continue;
                }
            }

            // WB-006: one execution at a time; overlapping runs are skipped.
            if (!empty($row['inProgress'])) {
                if ($shared) {
                    $database->put($id, [
                        'nextRun' => $def->nextAfter($fire, $now),
                        'skipped' => (int)$row['skipped'] + 1,
                        'lastOutcome' => ScheduledRunOutcome::OVERLAP->value,
                    ]);
                    $this->countRun($def, ScheduledRunOutcome::OVERLAP);
                    self::logInfo("Scheduled task '{$def->name}' skipped: previous run still in progress");
                }
                continue;
            }

            $set = ['inProgress' => 1, 'startedAt' => $now];
            $next = 0;
            if ($shared) {
                $next = $def->nextAfter($fire, $now);
                $set['nextRun'] = $next;
            } else if ($row['fixedRate'] > 0) {
                $set['nextRun'] = $now + $row['fixedRate'];
                $set['lastRun'] = $now;
            }
            $database->put($id, $set);
            $this->running++;
            $this->observe($def, self::METRIC_LATENESS, max(0, $now - $fire));

            go(function () use ($table, $id, $appCtx, $workerId, $def, $fire, $next) {
                self::logInfo("Executing Scheduled task '$id' on sch-worker-$workerId ");
                $startMs = $this->clock()->nowMs();
                $outcome = ScheduledRunOutcome::OK;
                try {
                    $job = function () use ($appCtx, $def): void {
                        $bean = $appCtx->beanByClass($def->className);
                        $bean->{$def->methodName}();
                    };
                    if ($def->onePodOnly) {
                        $outcome = $this->getLockRunner()->run($def, $fire, $next, $job);
                    } else {
                        $job();
                    }
                } catch (Throwable $e) {
                    self::logException($e);
                    $outcome = ScheduledRunOutcome::FAILED;
                } finally {
                    $this->running--;
                }

                $durationMs = max(0, $this->clock()->nowMs() - $startMs);
                $database = $table->getTable();
                $row = $database->get($id) ?? [];
                $set = [
                    'inProgress' => 0,
                    'lastOutcome' => $outcome->value,
                ];
                $ran = $outcome === ScheduledRunOutcome::OK || $outcome === ScheduledRunOutcome::FAILED;
                if ($ran) {
                    if ($def->hasSharedGrid()) {
                        $set['lastRun'] = intdiv($startMs, 1000);   // pods that did not run keep theirs
                    }
                    $set['lastDurationMs'] = $durationMs;
                    $set['runs'] = (int)($row['runs'] ?? 0) + 1;
                    $this->observe($def, self::METRIC_DURATION, $durationMs / 1000);
                } else {
                    $set['lockedOut'] = (int)($row['lockedOut'] ?? 0) + 1;
                }
                if ($outcome === ScheduledRunOutcome::FAILED) {
                    $set['failures'] = (int)($row['failures'] ?? 0) + 1;
                }
                if ($def->kind === ScheduledTaskDefinition::KIND_FIXED_DELAY) {
                    $now = $this->now();
                    $set['lastRun'] = $now;
                    $set['nextRun'] = $now + $def->fixedDelay;
                }
                $database->put($id, $set);
                $this->countRun($def, $outcome);
                if ($ran) {
                    self::logInfo("Scheduled task '{$def->name}' finished: {$outcome->label()} in {$durationMs} ms");
                }
            });
        }
    }

    public function getRunning(): int {
        return $this->running;
    }

    public function isStopping(): bool {
        return $this->stopping;
    }

    /**
     * Graceful stop (README P11): start no new runs and wait up to $graceSeconds
     * for the running ones. A run still going at the deadline keeps its lease
     * (fail closed: it may still be working until the process is killed).
     * Returns the number of abandoned runs. Must run inside a coroutine.
     */
    public function drain(float $graceSeconds): int {
        $this->stopping = true;
        $deadline = microtime(true) + max(0.0, $graceSeconds);
        if ($this->running > 0) {
            self::logWarning("Scheduler stopping: waiting up to {$graceSeconds}s for {$this->running} running task(s)");
        }
        while ($this->running > 0 && microtime(true) < $deadline) {
            Coroutine::sleep(0.1);
        }
        if ($this->running > 0) {
            self::logWarning("Scheduler stopping: abandoned {$this->running} running task(s); "
                . "their onePodOnly leases are kept until lockAtMostFor");
        }
        return $this->running;
    }

    private function countRun(ScheduledTaskDefinition $def, ScheduledRunOutcome $outcome): void {
        $this->metric(fn(PrometheusMetricRegistry $m) => $m->incr(self::METRIC_RUNS,
            ['task' => $def->name, 'outcome' => $outcome->label()]));
    }

    private function observe(ScheduledTaskDefinition $def, string $metric, float $value): void {
        $this->metric(fn(PrometheusMetricRegistry $m) => $m->observe($metric, $value, ['task' => $def->name]));
    }

    private function metric(callable $fn): void {
        try {
            if (isset($this->appCtx) && $this->appCtx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                $fn($this->appCtx->beanByClass(PrometheusMetricRegistry::class));
            }
        } catch (Throwable $e) {
            self::logDebug('Scheduled task metric not recorded: ' . $e::class);
        }
    }

    public function getPoolSize(): int {
        return $this->poolSize;
    }

    public function getQueueCapacity(): int {
        return $this->queueCapacity;
    }

    public function setPoolSize(int $poolSize): void {
        $this->poolSize = $poolSize;
    }

    public function setQueueCapacity(int $queueCapacity): void {
        $this->queueCapacity = $queueCapacity;
    }

}
