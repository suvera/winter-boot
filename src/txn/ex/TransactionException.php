<?php
declare(strict_types=1);

namespace dev\winterframework\txn\ex;

use RuntimeException;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\TxnError;

class TransactionException extends RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = TxnError::TRANSACTION_FAILED;
}