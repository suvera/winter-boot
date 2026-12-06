<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area MCP: MCP server, tools and schemas. Numbers are never reused or renumbered. */
enum McpError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-MCP-0000';

    public function template(): string {
        return 'Unclassified MCP error';
    }
}
