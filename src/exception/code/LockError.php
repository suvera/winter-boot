<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area LOCK: Locking and util/concurrent. Numbers are never reused or renumbered. */
enum LockError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-LOCK-0000';
    case CANCELLED    = 'WINTER-LOCK-0001';
    case LOCK_FAILED  = 'WINTER-LOCK-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified lock error',
            self::CANCELLED => 'The operation was cancelled',
            self::LOCK_FAILED => 'Lock operation failed',
        };
    }
}
