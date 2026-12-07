<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use Throwable;

/** The model still asked for tools after maxIterations model calls. */
class MaxIterationsExceededException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::MAX_ITERATIONS;

    public function __construct(?Throwable $previous = null) {
        parent::__construct('max_iterations', 500, $previous);
    }
}
