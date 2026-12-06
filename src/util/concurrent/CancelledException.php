<?php

declare(strict_types=1);

namespace dev\winterframework\util\concurrent;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\LockError;

/** Thrown by {@see CancellationToken::throwIfCancelled()}. */
class CancelledException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = LockError::UNCLASSIFIED;
}
