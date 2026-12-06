<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

/** Outcome of one scheduled fire, stored as an int in the shared table. */
enum ScheduledRunOutcome: int {
    case OK = 1;
    case FAILED = 2;
    case OVERLAP = 3;
    case MISSED = 4;
    case LOCKED = 5;
    case LOCK_ERROR = 6;

    /** The metric / actuator label. */
    public function label(): string {
        return match ($this) {
            self::OK => 'ok',
            self::FAILED => 'failed',
            self::OVERLAP => 'overlap',
            self::MISSED => 'missed',
            self::LOCKED => 'locked',
            self::LOCK_ERROR => 'lock_error',
        };
    }
}
