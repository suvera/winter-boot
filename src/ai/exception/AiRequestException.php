<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The provider rejected the request (400/404/413/422). Its message is never kept. */
class AiRequestException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::INVALID_REQUEST;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('invalid_request', 500, $previous);
    }
}
