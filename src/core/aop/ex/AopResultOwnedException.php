<?php
declare(strict_types=1);

namespace dev\winterframework\core\aop\ex;

use dev\winterframework\exception\code\AopError;

class AopResultOwnedException extends AopException {
    protected const DEFAULT_ERROR_CODE = AopError::RESULT_OWNED;


    public function __construct(
        private mixed $result = null
    ) {
        parent::__construct();
    }

    public function setResult(mixed $result): void {
        $this->result = $result;
    }

    public function getResult(): mixed {
        return $this->result;
    }

}