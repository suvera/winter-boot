<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class QueryTimeoutException extends TransientDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::QUERY_TIMEOUT;

}