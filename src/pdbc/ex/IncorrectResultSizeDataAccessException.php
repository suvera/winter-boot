<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class IncorrectResultSizeDataAccessException extends DataRetrievalFailureException {
    protected const DEFAULT_ERROR_CODE = PdbcError::INCORRECT_RESULT_SIZE;

}