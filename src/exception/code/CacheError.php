<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CACHE: cache/. Numbers are never reused or renumbered. */
enum CacheError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED           = 'WINTER-CACHE-0000';
    case OPERATION_FAILED       = 'WINTER-CACHE-0001';
    case VALUE_RETRIEVAL_FAILED = 'WINTER-CACHE-0002';
    case CACHE_NOT_FOUND        = 'WINTER-CACHE-0003';
    case VALUE_TYPE_MISMATCH    = 'WINTER-CACHE-0004';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified cache error',
            self::OPERATION_FAILED => 'Cache operation failed',
            self::VALUE_RETRIEVAL_FAILED => 'The cache value provider failed',
            self::CACHE_NOT_FOUND => 'No cache with that name',
            self::VALUE_TYPE_MISMATCH => 'The cached value is not of the expected type',
        };
    }
}
