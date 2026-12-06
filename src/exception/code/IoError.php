<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area IO: KV/queue stores, files and sockets. Numbers are never reused or renumbered. */
enum IoError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-IO-0000';

    public function template(): string {
        return 'Unclassified I/O error';
    }
}
