<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class NonTransientDataAccessException extends DataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::NON_TRANSIENT;

}