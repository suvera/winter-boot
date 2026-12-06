<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\WinterException;

/** CircuitBreakerRegistry::get() of a name not declared at startup (WINTER-RATE-0009). */
class CircuitBreakerException extends WinterException {
    protected const DEFAULT_ERROR_CODE = RateError::UNKNOWN_CIRCUIT_BREAKER;
}
