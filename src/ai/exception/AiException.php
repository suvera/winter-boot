<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use Throwable;

/**
 * Base of every AI failure (2.4+). Two codes: the WINTER-AI-NNNN error code
 * (bodies, logs, catalog) and a short stable getAiCode() ("rate_limited")
 * for RunFailed events and metric labels. The message is always the
 * generic text of the code: provider messages never reach it, because
 * error bodies echo HttpRestException messages.
 */
abstract class AiException extends HttpRestException {
    // Abstract: every concrete class sets its own code.
    protected const DEFAULT_ERROR_CODE = AiError::PROVIDER_ERROR;

    public function __construct(
        private readonly string $aiCode,
        int $status,
        ?Throwable $previous = null,
        ?string $message = null,
    ) {
        if (!isset(HttpStatus::$INTERNAL_SERVER_ERROR)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::getStatus($status), $message ?? static::DEFAULT_ERROR_CODE->template(), $previous);
    }

    /** Short stable code: rate_limited, overloaded, provider_unavailable, ... */
    public function getAiCode(): string {
        return $this->aiCode;
    }
}
