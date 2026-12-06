<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area IO: KV/queue stores, files and sockets. Numbers are never reused or renumbered. */
enum IoError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED               = 'WINTER-IO-0000';
    case FILE_NOT_FOUND             = 'WINTER-IO-0001';
    case KV_ERROR                   = 'WINTER-IO-0002';
    case QUEUE_ERROR                = 'WINTER-IO-0003';
    case DISK_FILE_OPEN_FAILED      = 'WINTER-IO-0004';
    case DISK_FILE_WRITE_FAILED     = 'WINTER-IO-0005';
    case PATH_EXISTS                = 'WINTER-IO-0006';
    case PATH_NOT_FOUND             = 'WINTER-IO-0007';
    case NOT_A_DIRECTORY            = 'WINTER-IO-0008';
    case FILE_OPEN_FAILED           = 'WINTER-IO-0009';
    case FILE_OPEN_FOR_WRITE_FAILED = 'WINTER-IO-0010';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified I/O error',
            self::FILE_NOT_FOUND => 'File not found',
            self::KV_ERROR => 'KV store operation failed',
            self::QUEUE_ERROR => 'Queue operation failed',
            self::DISK_FILE_OPEN_FAILED => 'Could not open the disk file',
            self::DISK_FILE_WRITE_FAILED => 'Could not write to the disk file',
            self::PATH_EXISTS => 'The file or directory already exists',
            self::PATH_NOT_FOUND => 'The file or directory does not exist',
            self::NOT_A_DIRECTORY => 'The path is not a directory',
            self::FILE_OPEN_FAILED => 'Could not open the file for reading',
            self::FILE_OPEN_FOR_WRITE_FAILED => 'Could not open the file for writing',
        };
    }
}
