<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area LOCK: Locking and util/concurrent. Numbers are never reused or renumbered. */
enum LockError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-LOCK-0000';

    public function template(): string {
        return 'Unclassified lock error';
    }
}
