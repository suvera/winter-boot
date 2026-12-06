<?php
declare(strict_types=1);

namespace dev\winterframework\txn\ex;

use dev\winterframework\exception\code\TxnError;

class TransactionUsageException extends TransactionException {
    protected const DEFAULT_ERROR_CODE = TxnError::USAGE;

}