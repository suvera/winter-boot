<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class EmptyResultDataAccessException extends IncorrectResultSizeDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::EMPTY_RESULT;

}