<?php
declare(strict_types=1);

namespace dev\winterframework\exception;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\ConfigError;

class PropertyException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = ConfigError::PROPERTY_INVALID;
}