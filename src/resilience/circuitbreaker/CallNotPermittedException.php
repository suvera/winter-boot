<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;

/**
 * An open circuit breaker refused the call without running it (2.4+):
 * 503 "Service temporarily unavailable" with Retry-After, WINTER-RATE-0003.
 * The breaker name is kept for the log, never put in the response.
 */
class CallNotPermittedException extends HttpRestException implements ResilienceRejection, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = RateError::CIRCUIT_OPEN;

    public function __construct(
        private readonly string $breakerName = '',
        private readonly int $retryAfterSeconds = 1,
    ) {
        if (!isset(HttpStatus::$SERVICE_UNAVAILABLE)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$SERVICE_UNAVAILABLE, 'Service temporarily unavailable');
    }

    public function getBreakerName(): string {
        return $this->breakerName;
    }

    public function getRetryAfterSeconds(): int {
        return $this->retryAfterSeconds;
    }

    public function getResponseHeaders(): array {
        return ['Retry-After' => (string)max(1, $this->retryAfterSeconds)];
    }
}
