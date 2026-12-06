<?php
declare(strict_types=1);

namespace dev\winterframework\io\queue;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\IoError;

class QueueException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = IoError::UNCLASSIFIED;
}