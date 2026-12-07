<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area MCP: MCP server, tools and schemas. Numbers are never reused or renumbered. */
enum McpError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED            = 'WINTER-MCP-0000';
    case DEFINITION              = 'WINTER-MCP-0001';
    case RESOURCE_NOT_FOUND      = 'WINTER-MCP-0002';
    case SCHEMA                  = 'WINTER-MCP-0003';
    case TOOL_ARGUMENT           = 'WINTER-MCP-0004';
    case TOOL_DENIED             = 'WINTER-MCP-0005';
    case NO_APPLICATION_CONTEXT  = 'WINTER-MCP-0006';
    case RESULT_TOO_DEEP         = 'WINTER-MCP-0007';
    case RESULT_NOT_FINITE       = 'WINTER-MCP-0008';
    case RESULT_UNSUPPORTED_TYPE = 'WINTER-MCP-0009';
    case PHPDOC_TYPE_SYNTAX      = 'WINTER-MCP-0010';
    /** A service tool parameter was derived as resolver-supplied, but no resolver supports it at call time (2.4+). */
    case RESOLVER_MISSING        = 'WINTER-MCP-0090';
    /** A malformed JSON-RPC message (parse error, invalid request) (2.4+). */
    case INVALID_REQUEST         = 'WINTER-MCP-0011';
    /** An unknown JSON-RPC method (2.4+). */
    case METHOD_NOT_FOUND        = 'WINTER-MCP-0012';
    /** JSON-RPC INTERNAL_ERROR answered to the client (2.4+). */
    case INTERNAL                = 'WINTER-MCP-0500';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified MCP error',
            self::DEFINITION => 'Invalid MCP definition',
            self::RESOURCE_NOT_FOUND => 'MCP resource not found',
            self::SCHEMA => 'Invalid MCP schema',
            self::TOOL_ARGUMENT => 'Invalid MCP tool arguments',
            self::TOOL_DENIED => 'MCP tool call denied',
            self::NO_APPLICATION_CONTEXT => 'McpServer needs an ApplicationContext for resources and prompts',
            self::RESULT_TOO_DEEP => 'The tool result is nested too deeply',
            self::RESULT_NOT_FINITE => 'The tool result contains NaN or infinity',
            self::RESULT_UNSUPPORTED_TYPE => 'The tool result contains an unsupported type',
            self::PHPDOC_TYPE_SYNTAX => 'Invalid PHPDoc type syntax',
            self::RESOLVER_MISSING => 'MCP tool parameter has no argument resolver',
            self::INVALID_REQUEST => 'Invalid MCP request',
            self::METHOD_NOT_FOUND => 'MCP method not found',
            self::INTERNAL => 'Internal MCP error',
        };
    }
}
