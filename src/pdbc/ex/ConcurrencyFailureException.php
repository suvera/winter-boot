<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class ConcurrencyFailureException extends TransientDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::CONCURRENCY_FAILURE;

}