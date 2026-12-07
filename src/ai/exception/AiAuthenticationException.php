<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The provider refused the API key (401/403). The key is never in any message. */
class AiAuthenticationException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::AUTH;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('auth', 500, $previous);
    }
}
