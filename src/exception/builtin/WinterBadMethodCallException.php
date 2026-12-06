<?php
declare(strict_types=1);

namespace dev\winterframework\exception\builtin;

use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CodedExceptionTrait;
use dev\winterframework\exception\code\CoreError;

/**
 * A coded \BadMethodCallException for framework throw sites (2.4+). Existing
 * catch (\BadMethodCallException) blocks still match. Throw sites attach a
 * specific code with ->withWinterErrorCode(); the class default is the
 * area's unclassified placeholder.
 */
class WinterBadMethodCallException extends \BadMethodCallException implements CodedException {
    use CodedExceptionTrait;

    protected const DEFAULT_ERROR_CODE = CoreError::UNCLASSIFIED;
}
