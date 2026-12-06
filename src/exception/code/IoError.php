<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area IO: KV/queue stores, files and sockets. Numbers are never reused or renumbered. */
enum IoError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED   = 'WINTER-IO-0000';
    case FILE_NOT_FOUND = 'WINTER-IO-0001';
    case KV_ERROR       = 'WINTER-IO-0002';
    case QUEUE_ERROR    = 'WINTER-IO-0003';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified I/O error',
            self::FILE_NOT_FOUND => 'File not found',
            self::KV_ERROR => 'KV store operation failed',
            self::QUEUE_ERROR => 'Queue operation failed',
        };
    }
}
