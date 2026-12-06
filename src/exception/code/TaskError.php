<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TASK: Async, scheduling, daemon threads and coroutine pools. Numbers are never reused or renumbered. */
enum TaskError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED      = 'WINTER-TASK-0000';
    case POOL_EXHAUSTED    = 'WINTER-TASK-0001';
    case SCHEDULING_FAILED = 'WINTER-TASK-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified task error',
            self::POOL_EXHAUSTED => 'The pool is exhausted',
            self::SCHEDULING_FAILED => 'Scheduled task setup failed',
        };
    }
}
