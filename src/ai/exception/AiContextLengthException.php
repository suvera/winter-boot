<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The prompt exceeds the model context window. */
class AiContextLengthException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::CONTEXT_LENGTH;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('context_length', 500, $previous);
    }
}
