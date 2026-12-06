<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CACHE: cache/. Numbers are never reused or renumbered. */
enum CacheError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-CACHE-0000';

    public function template(): string {
        return 'Unclassified cache error';
    }
}
