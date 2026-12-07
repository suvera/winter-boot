<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** Billing or quota exhausted at the provider (402). */
class AiQuotaException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::QUOTA;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('quota', 500, $previous);
    }
}
