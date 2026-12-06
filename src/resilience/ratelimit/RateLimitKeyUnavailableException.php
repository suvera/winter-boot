<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\WinterException;

/**
 * A limiter keyed by IP, header or principal was called with no current
 * HTTP request (scheduler, task worker, CLI) and onNoRequest is 'error'
 * (2.4+). Not a client error: it is a 500 on a request.
 */
class RateLimitKeyUnavailableException extends WinterException {
    protected const DEFAULT_ERROR_CODE = RateError::KEY_UNAVAILABLE;
}
