<?php
declare(strict_types=1);

namespace dev\winterframework\ppa\exception;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\PdbcError;

class PpaException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = PdbcError::UNCLASSIFIED;
}