<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area SESSION: Request sessions. Numbers are never reused or renumbered. */
enum SessionError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED       = 'WINTER-SESSION-0000';
    case INVALID_TABLE_NAME = 'WINTER-SESSION-0001';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified session error',
            self::INVALID_TABLE_NAME => 'Invalid session table name',
        };
    }
}
