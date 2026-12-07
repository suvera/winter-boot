<?php
declare(strict_types=1);

namespace dev\winterframework\ai\tool;

/**
 * What a tool call gives back to the model. $outcome is one of ok,
 * tool_error, denied, internal (the /mcp outcomes) or unknown_tool,
 * invalid_arguments (the model's own mistakes).
 */
final class ToolResult {
    public const OK = 'ok';
    public const TOOL_ERROR = 'tool_error';
    public const DENIED = 'denied';
    public const INTERNAL = 'internal';
    public const UNKNOWN_TOOL = 'unknown_tool';
    public const INVALID_ARGUMENTS = 'invalid_arguments';

    public function __construct(
        public readonly string $text,
        public readonly string $outcome = self::OK,
    ) {
    }

    public function isError(): bool {
        return $this->outcome !== self::OK;
    }

    public static function error(string $text, string $outcome = self::TOOL_ERROR): self {
        return new self($text, $outcome);
    }
}
