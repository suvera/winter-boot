<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TASK: Async, scheduling, daemon threads and coroutine pools. Numbers are never reused or renumbered. */
enum TaskError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-TASK-0000';

    public function template(): string {
        return 'Unclassified task error';
    }
}
