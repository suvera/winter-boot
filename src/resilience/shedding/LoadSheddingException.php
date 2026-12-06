<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\shedding;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;

/** The worker is overloaded and refused the request before routing (2.4+): 503, Retry-After 1, WINTER-RATE-0004. */
class LoadSheddingException extends HttpRestException implements ResilienceRejection, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = RateError::LOAD_SHED;

    public function __construct() {
        if (!isset(HttpStatus::$SERVICE_UNAVAILABLE)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$SERVICE_UNAVAILABLE, 'Service temporarily unavailable');
    }

    public function getResponseHeaders(): array {
        return ['Retry-After' => '1'];
    }
}
