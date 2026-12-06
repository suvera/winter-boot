<?php
declare(strict_types=1);

namespace dev\winterframework\mcp\exception;

use dev\winterframework\exception\WinterException;
use dev\winterframework\exception\code\McpError;

/**
 * Thrown by a tool method for an argument the model can fix. The message
 * is returned to the model as an isError result, so it must not contain
 * secrets or echo large inputs.
 */
class McpToolArgumentException extends WinterException {
    protected const DEFAULT_ERROR_CODE = McpError::TOOL_ARGUMENT;
}
