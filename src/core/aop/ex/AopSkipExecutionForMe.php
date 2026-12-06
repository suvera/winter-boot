<?php
declare(strict_types=1);

namespace dev\winterframework\core\aop\ex;

use dev\winterframework\exception\code\AopError;

class AopSkipExecutionForMe extends AopResultOwnedException {
    protected const DEFAULT_ERROR_CODE = AopError::SKIP_FOR_ME;

}