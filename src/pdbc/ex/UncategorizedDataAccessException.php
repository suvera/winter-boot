<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class UncategorizedDataAccessException extends DataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::UNCATEGORIZED;

}