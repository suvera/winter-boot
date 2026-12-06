<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area MCP: MCP server, tools and schemas. Numbers are never reused or renumbered. */
enum McpError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED       = 'WINTER-MCP-0000';
    case DEFINITION         = 'WINTER-MCP-0001';
    case RESOURCE_NOT_FOUND = 'WINTER-MCP-0002';
    case SCHEMA             = 'WINTER-MCP-0003';
    case TOOL_ARGUMENT      = 'WINTER-MCP-0004';
    case TOOL_DENIED        = 'WINTER-MCP-0005';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified MCP error',
            self::DEFINITION => 'Invalid MCP definition',
            self::RESOURCE_NOT_FOUND => 'MCP resource not found',
            self::SCHEMA => 'Invalid MCP schema',
            self::TOOL_ARGUMENT => 'Invalid MCP tool arguments',
            self::TOOL_DENIED => 'MCP tool call denied',
        };
    }
}
