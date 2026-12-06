<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

use Closure;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\SchedulingTaskException;
use dev\winterframework\util\Clock;
use dev\winterframework\util\concurrent\Lock;
use dev\winterframework\util\concurrent\LockException;
use dev\winterframework\util\concurrent\LockManager;
use dev\winterframework\util\log\Wlf4p;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * onePodOnly (doc 05 §6.4): one lease per task across pods. Acquire without
 * waiting, fail closed when the store cannot be reached, extend the lease
 * while the task runs, and after a short run keep it until the hold instant
 * H = min(F + lockAtLeastFor, N - 1). Per-run state lives in the call, so
 * concurrent runs in one scheduler process never share it. The owner token
 * is never logged; store failures log the exception class and lock name only.
 */
final class ScheduledLockRunner {
    use Wlf4p;

    /** @var array<string, LockManager> per process, resolved on first use */
    private array $managers = [];

    /**
     * @param Closure(string $task): void|null $onLeaseLost
     */
    public function __construct(
        private readonly ApplicationContext $ctx,
        private readonly Clock $clock,
        private readonly ?Closure $onLeaseLost = null
    ) {
    }

    public function manager(ScheduledTaskDefinition $def): LockManager {
        if (isset($this->managers[$def->lockManager])) {
            return $this->managers[$def->lockManager];
        }
        $name = $def->lockManager;
        $bean = $this->ctx->hasBeanByName($name) ? $this->ctx->beanByName($name) : $this->ctx->beanByClass($name);
        if (!$bean instanceof LockManager) {
            throw new SchedulingTaskException("onePodOnly lock manager '$name' of task '{$def->name}' is not a LockManager")
                ->withWinterErrorCode(CronError::LOCK_MANAGER_NOT_BEAN);
        }
        return $this->managers[$name] = $bean;
    }

    /** First tick of the scheduler process: a node-local lock cannot give cluster-once runs. */
    public function assertDistributed(ScheduledTaskDefinition $def): void {
        $lock = $this->manager($def)->provideLock($def->lockName, $def->lockAtMostFor);
        if (!$lock->isDistributed()) {
            throw new SchedulingTaskException("onePodOnly needs a distributed LockManager: '{$def->lockManager}' of "
                . "task '{$def->name}' is node-local (use PdoLockManager, RedisLockManager or another StoreLockManager)")
                ->withWinterErrorCode(CronError::LOCK_MANAGER_NOT_DISTRIBUTED);
        }
    }

    /**
     * Run $job under the task's lease for fire $fire whose next fire is $next.
     * Returns LOCKED or LOCK_ERROR without running, OK after a run; a job
     * exception is rethrown after the lease is handled.
     */
    public function run(ScheduledTaskDefinition $def, int $fire, int $next, callable $job): ScheduledRunOutcome {
        try {
            $lock = $this->manager($def)->provideLock($def->lockName, $def->lockAtMostFor);
            $acquired = $lock->tryLock(0);
        } catch (Throwable $e) {
            self::logError("Scheduled task '{$def->name}' skipped: lock store error (" . $e::class
                . ") for lock '{$def->lockName}'");
            return ScheduledRunOutcome::LOCK_ERROR;
        }
        if (!$acquired) {
            self::logDebug("Scheduled task '{$def->name}' skipped: another pod holds '{$def->lockName}'");
            return ScheduledRunOutcome::LOCKED;
        }

        $stop = $def->heartbeat ? $this->startHeartbeat($def, $lock) : null;
        try {
            $job();
        } finally {
            $stop?->push(true);
            $this->finish($def, $lock, $fire, $next);
        }
        return ScheduledRunOutcome::OK;
    }

    private function startHeartbeat(ScheduledTaskDefinition $def, Lock $lock): Channel {
        $stop = new Channel(1);
        $interval = max(1, intdiv($def->lockAtMostFor, 3));
        go(function () use ($stop, $interval, $lock, $def): void {
            while ($stop->pop($interval) === false) {
                try {
                    $lock->update($def->lockAtMostFor);
                } catch (LockException) {
                    self::logError("Scheduled task '{$def->name}': lease lost while running (lock '{$def->lockName}')");
                    if ($this->onLeaseLost !== null) {
                        ($this->onLeaseLost)($def->name);
                    }
                    return;
                } catch (Throwable $e) {
                    self::logError("Scheduled task '{$def->name}': lease heartbeat failed (" . $e::class
                        . ") for lock '{$def->lockName}'");
                }
            }
        });
        return $stop;
    }

    /**
     * Hold the lease until about H (dropping the handle), or release it when
     * H has passed. update() takes whole seconds, so the remaining time is
     * rounded up: the lease then ends before H + 1 <= N, never at the next
     * fire. Rounding down would release at once whenever H - now < 1, which is
     * every run with lockAtLeastFor 1 (minGap 2).
     */
    private function finish(ScheduledTaskDefinition $def, Lock $lock, int $fire, int $next): void {
        if (!$lock->isLocked()) {
            return;
        }
        $hold = FireGrid::holdUntil($fire, $def->lockAtLeastFor, $next);
        $left = $hold - $this->clock->nowMs() / 1000;
        try {
            if ($left > 0) {
                $lock->update((int)ceil($left));
            } else {
                $lock->unlock();
            }
        } catch (Throwable $e) {
            self::logWarning("Scheduled task '{$def->name}': could not release lock '{$def->lockName}' ("
                . $e::class . "); it expires after lockAtMostFor");
        }
    }
}
