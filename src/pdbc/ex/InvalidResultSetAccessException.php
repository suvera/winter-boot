<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class InvalidResultSetAccessException extends NonTransientDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::INVALID_RESULT_SET_ACCESS;

}