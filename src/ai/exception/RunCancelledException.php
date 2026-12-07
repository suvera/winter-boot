<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The run was cancelled; call() throws it, streamTo() ends with RunFinished{status: cancelled}. */
class RunCancelledException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::CANCELLED;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('cancelled', 500, $previous);
    }
}
