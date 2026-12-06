<?php
declare(strict_types=1);

namespace dev\winterframework\pdbc\ex;

use dev\winterframework\exception\code\PdbcError;

class SQLFeatureNotSupportedException extends NonTransientDataAccessException {
    protected const DEFAULT_ERROR_CODE = PdbcError::FEATURE_NOT_SUPPORTED;

}