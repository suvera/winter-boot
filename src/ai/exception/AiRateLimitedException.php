<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The provider answered 429: 503 to the caller (client-visible), never a 429. */
class AiRateLimitedException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::RATE_LIMITED;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('rate_limited', 503, $previous);
    }
}
