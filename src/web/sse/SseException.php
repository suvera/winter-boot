<?php

declare(strict_types=1);

namespace dev\winterframework\web\sse;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\RestError;

/** A server-sent event stream could not be parsed (e.g. an event over the size cap). */
class SseException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = RestError::UNCLASSIFIED;
}
