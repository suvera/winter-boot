<?php
declare(strict_types=1);

namespace dev\winterframework\exception;

use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\WebError;

class DuplicatePathException extends \RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = WebError::DUPLICATE_PATH;
}