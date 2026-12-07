<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;

/** A winter.ai.* setting is unknown, not supported yet or invalid: startup stops. */
class AiConfigurationException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::CONFIG_INVALID;

    public function __construct(string $message) {
        parent::__construct('config', 500, null, $message);
    }
}
