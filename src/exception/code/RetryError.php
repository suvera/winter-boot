<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area RETRY: Retries and concurrency limits (doc 04). Numbers are never reused or renumbered. */
enum RetryError: string implements ErrorCode {
    case UNCLASSIFIED              = 'WINTER-RETRY-0000';
    case RETRY_EXHAUSTED           = 'WINTER-RETRY-0001';
    case CONCURRENCY_LIMIT         = 'WINTER-RETRY-0002';
    case RETRYABLE_NOT_ALLOWED     = 'WINTER-RETRY-0003';
    case INVALID_RETRY_ATTRIBUTE   = 'WINTER-RETRY-0004';
    case UNKNOWN_POLICY            = 'WINTER-RETRY-0005';
    case INVALID_RECOVER           = 'WINTER-RETRY-0006';
    case INVALID_CONCURRENCY_LIMIT = 'WINTER-RETRY-0007';
    case LIMITER_CAP_REACHED       = 'WINTER-RETRY-0008';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified retry error',
            self::RETRY_EXHAUSTED => 'The operation failed after {attempts} attempt(s)',
            self::CONCURRENCY_LIMIT => 'Service temporarily overloaded',
            self::RETRYABLE_NOT_ALLOWED => '#[Retryable] is not allowed here',
            self::INVALID_RETRY_ATTRIBUTE => 'Invalid retry settings',
            self::UNKNOWN_POLICY => 'Unknown retry policy',
            self::INVALID_RECOVER => 'Invalid #[Retryable] fallbackMethod',
            self::INVALID_CONCURRENCY_LIMIT => 'Invalid concurrency limit',
            self::LIMITER_CAP_REACHED => 'Too many concurrency limiters',
        };
    }

    public function title(): ?string {
        return match ($this) {
            self::CONCURRENCY_LIMIT => 'Service unavailable',
            default => null,
        };
    }

    public function isClientVisible(): bool {
        return $this === self::CONCURRENCY_LIMIT;
    }
}
