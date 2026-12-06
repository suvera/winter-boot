<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class CannotGetConnectionException extends NonTransientDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::CANNOT_GET_CONNECTION;

}