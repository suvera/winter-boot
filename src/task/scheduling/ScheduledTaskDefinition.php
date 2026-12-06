<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

use DateTimeZone;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\task\scheduling\cron\CronExpression;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\util\log\Wlf4p;

/**
 * One scheduled task, fully resolved in the master at boot and inherited by
 * every forked process (read-only afterwards). The shared table row only
 * holds ints; the definition is looked up by its id.
 */
final class ScheduledTaskDefinition {
    use Wlf4p;

    public const int KIND_FIXED_DELAY = 1;
    public const int KIND_FIXED_RATE = 2;
    public const int KIND_CRON = 3;

    public const int MAX_LOCK_NAME = 191;
    public const int MIN_AT_MOST_FOR = 3;
    public const int MIN_GAP = 2;

    public function __construct(
        public readonly int $id,
        public readonly string $className,
        public readonly string $methodName,
        public readonly int $kind,
        public readonly int $fixedDelay = 0,
        public readonly int $fixedRate = 0,
        public readonly int $initialDelay = 0,
        public readonly ?CronExpression $cron = null,
        public readonly ?DateTimeZone $zone = null,
        public readonly MissedRun $missedRun = MissedRun::SKIP,
        public readonly int $misfireGraceSeconds = 60,
        public readonly bool $onePodOnly = false,
        public readonly string $lockName = '',
        public readonly string $lockManager = '',
        public readonly int $lockAtMostFor = 0,
        public readonly int $lockAtLeastFor = 0,
        public readonly bool $heartbeat = true,
        public readonly string $name = '',
    ) {
    }

    /** A plain fixed-delay / fixed-rate task, as enqueued before 2.4. */
    public static function fixed(int $id, string $className, string $methodName, int $fixedDelay, int $fixedRate,
                                 int $initialDelay): self {
        return new self($id, $className, $methodName, $fixedRate > 0 ? self::KIND_FIXED_RATE : self::KIND_FIXED_DELAY,
            $fixedDelay, $fixedRate, $initialDelay, name: $className . '::' . $methodName);
    }

    public static function isValidLockName(string $name): bool {
        return strlen($name) <= self::MAX_LOCK_NAME && preg_match('/^[A-Za-z0-9:._\-]+$/', $name) === 1;
    }

    public static function defaultLockName(string $className, string $methodName): string {
        return 'scheduled:' . str_replace('\\', '.', $className) . '::' . $methodName;
    }

    public function isCron(): bool {
        return $this->kind === self::KIND_CRON;
    }

    /** Fires are shared instants across pods (cron, or a onePodOnly epoch-grid fixed rate). */
    public function hasSharedGrid(): bool {
        return $this->kind === self::KIND_CRON || ($this->onePodOnly && $this->kind === self::KIND_FIXED_RATE);
    }

    public function triggerText(): string {
        return match ($this->kind) {
            self::KIND_CRON => 'cron "' . $this->cron->getExpression() . '" zone ' . $this->zone->getName(),
            self::KIND_FIXED_RATE => 'fixedRate ' . $this->fixedRate . 's' . ($this->onePodOnly ? ' (epoch grid)' : ''),
            default => 'fixedDelay ' . $this->fixedDelay . 's',
        };
    }

    /**
     * Resolve an attribute whose placeholders were already resolved
     * (Scheduled::setPropertyValues) against the configured defaults.
     * Returns null for a disabled task (cron "-").
     *
     * @throws AnnotationException with a CronError code (doc 05 §6.6)
     */
    public static function fromAttribute(int $id, Scheduled $attr, string $className, string $methodName,
                                         SchedulingDefaults $defaults): ?self {
        $where = $className . '::' . $methodName;
        $name = $attr->name !== '' ? $attr->name : $where;
        if ($attr->cron !== '' && $attr->isDisabled()) {
            self::logInfo("Scheduled task '$name' disabled (cron \"-\")");
            return null;
        }
        // Trigger combinations were checked by Scheduled::init() before the
        // placeholders resolved (resolution copies a "...String" value into its
        // int twin, so the pair checks must not run again). The resolved cron
        // and zone are parsed below.

        $cron = null;
        $zone = null;
        if ($attr->cron !== '') {
            $kind = self::KIND_CRON;
            $cron = Scheduled::parseCron($attr->cron, $where);
            $zone = SchedulingDefaults::zone(
                $attr->zone !== '' ? $attr->zone : $defaults->zone,
                $attr->zone !== '' ? "Annotation #[Scheduled] parameter 'zone' of $where" : 'winter.task.scheduling.zone'
            );
        } else {
            $kind = $attr->fixedRate > 0 ? self::KIND_FIXED_RATE : self::KIND_FIXED_DELAY;
        }
        $grace = $attr->misfireGraceSeconds >= 0 ? $attr->misfireGraceSeconds : $defaults->misfireGraceSeconds;

        $lockName = '';
        $lockManager = '';
        $atMost = 0;
        $atLeast = 0;
        if ($attr->onePodOnly) {
            $lockManager = $attr->lockManager !== '' ? $attr->lockManager : $defaults->lockManager;
            if ($lockManager === '') {
                throw self::onePod("onePodOnly needs a lock manager: set 'lockManager' or "
                    . "winter.task.scheduling.lock.manager", $where);
            }
            $lockName = $attr->lockName !== '' ? $attr->lockName : self::defaultLockName($className, $methodName);
            if (!self::isValidLockName($lockName)) {
                throw self::onePod('the onePodOnly lock name must be 1-' . self::MAX_LOCK_NAME
                    . ' characters of [A-Za-z0-9:._-]', $where);
            }
            $atMost = $attr->lockAtMostFor > 0 ? $attr->lockAtMostFor : $defaults->lockAtMostFor;
            if ($atMost < self::MIN_AT_MOST_FOR) {
                throw self::onePod('lockAtMostFor must be at least ' . self::MIN_AT_MOST_FOR
                    . ' seconds: a pod dying mid-run would otherwise hold the lease forever or the heartbeat '
                    . 'could not keep up', $where);
            }
            $minGap = $kind === self::KIND_CRON ? $cron->minGapSeconds() : $attr->fixedRate;
            if ($minGap < self::MIN_GAP) {
                throw self::onePod("onePodOnly needs at least " . self::MIN_GAP . " seconds between fires "
                    . "(smallest gap: $minGap s)", $where);
            }
            $explicit = $attr->lockAtLeastFor >= 0 ? $attr->lockAtLeastFor : $defaults->lockAtLeastFor;
            if ($explicit === null) {
                $atLeast = FireGrid::autoAtLeastFor($minGap, $atMost);
            } else {
                if ($explicit >= $atMost) {
                    throw self::onePod("lockAtLeastFor ($explicit s) must be shorter than lockAtMostFor ($atMost s)", $where);
                }
                if ($explicit >= $minGap) {
                    throw self::onePod("lockAtLeastFor ($explicit s) must be shorter than the smallest gap between "
                        . "fires ($minGap s), or every pod is locked out of the next fire", $where);
                }
                if ($explicit === 0) {
                    self::logWarning("Scheduled task '$name': lockAtLeastFor 0 lets a short run repeat on a pod "
                        . "that reaches the same fire a moment later");
                }
                $atLeast = $explicit;
            }
        }

        return new self(
            id: $id,
            className: $className,
            methodName: $methodName,
            kind: $kind,
            fixedDelay: $attr->fixedDelay,
            fixedRate: $attr->fixedRate,
            initialDelay: $attr->initialDelay,
            cron: $cron,
            zone: $zone,
            missedRun: $attr->missedRun,
            misfireGraceSeconds: $grace,
            onePodOnly: $attr->onePodOnly,
            lockName: $lockName,
            lockManager: $lockManager,
            lockAtMostFor: $atMost,
            lockAtLeastFor: $atLeast,
            heartbeat: $defaults->heartbeat,
            name: $name,
        );
    }

    private static function onePod(string $message, string $where): AnnotationException {
        return new AnnotationException("Annotation #[Scheduled], $message " . $where)
            ->withWinterErrorCode(CronError::INVALID_ONE_POD_ONLY);
    }

    /**
     * First nextRun at enqueue: cron next(now); onePodOnly fixed rate the
     * first epoch-grid point >= now + initialDelay; other fixed timings
     * now + initialDelay, as before 2.4.
     */
    public function firstRun(int $now): int {
        if ($this->kind === self::KIND_CRON) {
            return $this->cron->nextTimestamp($now, $this->zone) ?? PHP_INT_MAX;
        }
        if ($this->onePodOnly && $this->kind === self::KIND_FIXED_RATE) {
            return FireGrid::epochGridFirst($now, $this->initialDelay, $this->fixedRate);
        }
        return $now + max(0, $this->initialDelay);
    }

    /** The fire after $fire for a shared grid, later than $now - 1 for cron (doc 05 §6.4). */
    public function nextAfter(int $fire, int $now): int {
        if ($this->kind === self::KIND_CRON) {
            return $this->cron->nextTimestamp(max($fire, $now - 1), $this->zone) ?? PHP_INT_MAX;
        }
        return FireGrid::epochGridNext($fire, $now, $this->fixedRate);
    }

    /** The first shared-grid fire strictly after $now (a skipped, missed fire). */
    public function nextAfterNow(int $fire, int $now): int {
        if ($this->kind === self::KIND_CRON) {
            return $this->cron->nextTimestamp($now, $this->zone) ?? PHP_INT_MAX;
        }
        return FireGrid::epochGridNext($fire, $now, $this->fixedRate);
    }
}
