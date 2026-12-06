<?php
namespace dev\winterframework\exception;

use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\MigrError;

class OpenSearchMigrationException extends \RuntimeException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = MigrError::OPENSEARCH_MIGRATION_FAILED;
}
