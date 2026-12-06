<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling\cron;

use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\WinterException;

/**
 * A cron expression that cannot be parsed. The message names the field
 * position and the reason only, never the raw value (it may come from env).
 */
class InvalidCronExpressionException extends WinterException {
    protected const DEFAULT_ERROR_CODE = CronError::INVALID_EXPRESSION;
}
