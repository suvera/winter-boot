<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The provider is overloaded (529 / overloaded_error): 503, client-visible. */
class AiOverloadedException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::OVERLOADED;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('overloaded', 503, $previous);
    }
}
