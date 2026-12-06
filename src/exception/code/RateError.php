<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area RATE: rate limits, circuit breakers and load shedding (doc 07). Numbers are never reused or renumbered. */
enum RateError: string implements ErrorCode {
    case UNCLASSIFIED            = 'WINTER-RATE-0000';
    case RATE_LIMITED            = 'WINTER-RATE-0001';
    case RATE_STORE_UNAVAILABLE  = 'WINTER-RATE-0002';
    case CIRCUIT_OPEN            = 'WINTER-RATE-0003';
    case LOAD_SHED               = 'WINTER-RATE-0004';
    case KEY_UNAVAILABLE         = 'WINTER-RATE-0005';
    case INVALID_RATE_LIMIT      = 'WINTER-RATE-0006';
    case STORE_NOT_CONFIGURED    = 'WINTER-RATE-0007';
    case INVALID_CIRCUIT_BREAKER = 'WINTER-RATE-0008';
    case UNKNOWN_CIRCUIT_BREAKER = 'WINTER-RATE-0009';
    case INVALID_TRUSTED_PROXIES = 'WINTER-RATE-0010';
    case SHEDDING_NEEDS_HOOKS    = 'WINTER-RATE-0011';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified rate limit error',
            self::RATE_LIMITED => 'Too many requests',
            self::RATE_STORE_UNAVAILABLE, self::CIRCUIT_OPEN, self::LOAD_SHED => 'Service temporarily unavailable',
            self::KEY_UNAVAILABLE => 'Rate limit key unavailable',
            self::INVALID_RATE_LIMIT => 'Invalid rate limit',
            self::STORE_NOT_CONFIGURED => 'Rate limit store not configured',
            self::INVALID_CIRCUIT_BREAKER => 'Invalid circuit breaker',
            self::UNKNOWN_CIRCUIT_BREAKER => 'Unknown circuit breaker',
            self::INVALID_TRUSTED_PROXIES => 'Invalid trusted proxies',
            self::SHEDDING_NEEDS_HOOKS => 'Load shedding needs coroutine hooks',
        };
    }

    public function title(): ?string {
        return match ($this) {
            self::RATE_LIMITED => 'Too many requests',
            self::RATE_STORE_UNAVAILABLE, self::CIRCUIT_OPEN, self::LOAD_SHED => 'Service unavailable',
            default => null,
        };
    }

    public function isClientVisible(): bool {
        return match ($this) {
            self::RATE_LIMITED, self::RATE_STORE_UNAVAILABLE, self::CIRCUIT_OPEN, self::LOAD_SHED => true,
            default => false,
        };
    }
}
