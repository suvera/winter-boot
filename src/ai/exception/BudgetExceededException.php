<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;

/** The run's input plus output tokens reached maxRunTokens: 429, client-visible. */
class BudgetExceededException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::BUDGET_EXCEEDED;

    public function __construct(private readonly int $used = 0, private readonly int $limit = 0) {
        parent::__construct('budget_exceeded', 429);
    }

    public function getUsed(): int {
        return $this->used;
    }

    public function getLimit(): int {
        return $this->limit;
    }
}
