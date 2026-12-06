<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;

/**
 * A rate limit refused the call (2.4+): 429 "Too many requests" with
 * Retry-After and, when enabled, the IETF draft RateLimit and
 * RateLimit-Policy headers. Under onStoreFailure: deny with the store
 * unreachable it is a 503 "Service temporarily unavailable" with
 * Retry-After: 1 (WINTER-RATE-0002). Messages are fixed: limiter names,
 * limits and keys are only in the getters and the server log.
 */
class RateLimitExceededException extends HttpRestException implements ResilienceRejection, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = RateError::RATE_LIMITED;

    public const MESSAGE = 'Too many requests';
    public const MESSAGE_UNAVAILABLE = 'Service temporarily unavailable';

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers RateLimit / RateLimit-Policy (Retry-After is added here)
     */
    public function __construct(
        private string $limiterName,
        private ?RateLimitDecision $decision,
        array $headers = [],
        private string $keySource = '',
        private bool $storeUnavailable = false,
    ) {
        if (!isset(HttpStatus::$TOO_MANY_REQUESTS)) {
            HttpStatus::init();
        }
        if ($storeUnavailable) {
            parent::__construct(HttpStatus::$SERVICE_UNAVAILABLE, self::MESSAGE_UNAVAILABLE);
            $this->withWinterErrorCode(RateError::RATE_STORE_UNAVAILABLE);
            $this->headers = ['Retry-After' => '1'];
        } else {
            parent::__construct(HttpStatus::$TOO_MANY_REQUESTS, self::MESSAGE);
            $this->headers = ['Retry-After' => (string)max(1, $decision?->retryAfterSeconds ?? 1)] + $headers;
        }
    }

    public static function storeUnavailable(string $limiterName, string $keySource = ''): self {
        return new self($limiterName, null, [], $keySource, true);
    }

    public function getLimiterName(): string {
        return $this->limiterName;
    }

    public function getDecision(): ?RateLimitDecision {
        return $this->decision;
    }

    /** 'ip', 'header', 'principal', ... (never the key itself). */
    public function getKeySource(): string {
        return $this->keySource;
    }

    public function isStoreUnavailable(): bool {
        return $this->storeUnavailable;
    }

    public function getResponseHeaders(): array {
        return $this->headers;
    }
}
