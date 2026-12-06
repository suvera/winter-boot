<?php
declare(strict_types=1);

namespace dev\winterframework\cache;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\CacheError;

class ValueRetrievalException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = CacheError::VALUE_RETRIEVAL_FAILED;
}