<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\concurrent;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;
use dev\winterframework\exception\code\RetryError;

/**
 * A #[ConcurrencyLimit] had no free permit (2.4+): 503 with Retry-After: 1.
 * The message is always the generic "Service temporarily overloaded",
 * because error bodies echo HttpRestException messages; the limiter name
 * and limit are in the getters and the server-side INFO line only.
 */
class ConcurrencyLimitExceededException extends HttpRestException implements ResilienceRejection, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = RetryError::CONCURRENCY_LIMIT;

    public const MESSAGE = 'Service temporarily overloaded';

    public function __construct(private string $limiterName, private int $limit) {
        if (!isset(HttpStatus::$SERVICE_UNAVAILABLE)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$SERVICE_UNAVAILABLE, self::MESSAGE);
    }

    public function getLimiterName(): string {
        return $this->limiterName;
    }

    public function getLimit(): int {
        return $this->limit;
    }

    public function getResponseHeaders(): array {
        return ['Retry-After' => '1'];
    }
}
