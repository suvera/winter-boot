<?php
declare(strict_types=1);

namespace dev\winterframework\ai\exception;

use dev\winterframework\exception\code\AiError;

/**
 * A tool source of the run cannot be bound: unknown or hidden name, no MCP
 * tools in this context, or two tools mapping to one provider name.
 * Raised before any model call.
 */
class ToolBindingException extends AiException {
    protected const DEFAULT_ERROR_CODE = AiError::TOOL_BINDING;

    public function __construct(string $tool, string $reason) {
        $shown = (string)preg_replace('/[^A-Za-z0-9_.*-]/', '?', mb_strcut($tool, 0, 128));
        parent::__construct('tool_binding', 500, null, 'AI tool "' . $shown . '" cannot be used: ' . $reason);
        $this->withWinterErrorCode(AiError::TOOL_BINDING, ['tool' => $shown]);
    }
}
