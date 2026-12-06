<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TASK: Async, scheduling, daemon threads and coroutine pools. Numbers are never reused or renumbered. */
enum TaskError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED         = 'WINTER-TASK-0000';
    case POOL_EXHAUSTED       = 'WINTER-TASK-0001';
    case SCHEDULING_FAILED    = 'WINTER-TASK-0002';
    case ASYNC_ARGS_TOO_LARGE = 'WINTER-TASK-0003';
    case ASYNC_QUEUE_FULL     = 'WINTER-TASK-0004';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified task error',
            self::POOL_EXHAUSTED => 'The pool is exhausted',
            self::SCHEDULING_FAILED => 'Scheduled task setup failed',
            self::ASYNC_ARGS_TOO_LARGE => 'The async task arguments are too large',
            self::ASYNC_QUEUE_FULL => 'The async queue is full',
        };
    }
}
