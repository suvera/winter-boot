<?php
declare(strict_types=1);

namespace dev\winterframework\txn\ex;

use dev\winterframework\exception\code\TxnError;

class NestedTransactionNotSupportedException extends TransactionUsageException {
    protected const DEFAULT_ERROR_CODE = TxnError::NESTED_NOT_SUPPORTED;

}