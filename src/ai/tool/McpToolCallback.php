<?php
declare(strict_types=1);

namespace dev\winterframework\ai\tool;

use dev\winterframework\mcp\McpToolDefinition;
use dev\winterframework\mcp\McpToolExecutor;
use dev\winterframework\mcp\invoke\McpInvocationResult;
use dev\winterframework\web\http\HttpRequest;

/**
 * An #[McpTool] method as an AI tool: the call goes through
 * {@see McpToolExecutor}, the exact /mcp pipeline (validation,
 * McpToolInterceptor beforeCall/afterCall, invoker, result shaping), with
 * the current HTTP request as the caller. The model sees what /mcp would
 * send as content[0].text.
 */
final class McpToolCallback implements ToolCallback {
    public function __construct(
        private readonly McpToolDefinition $tool,
        private readonly McpToolExecutor $executor,
    ) {
    }

    public function getName(): string {
        return $this->tool->name;
    }

    public function getDescription(): string {
        return $this->tool->description;
    }

    public function getInputSchema(): array {
        return $this->tool->inputSchema;
    }

    public function getDefinition(): McpToolDefinition {
        return $this->tool;
    }

    public function call(array $arguments, ?HttpRequest $request): ToolResult {
        if ($request === null) {
            // Bound only inside a request (ToolBinder); never reached otherwise.
            return ToolResult::error('internal error', ToolResult::INTERNAL);
        }
        $outcome = $this->executor->execute($this->tool, $arguments, $request, null, McpToolExecutor::CHANNEL_AGENT);
        $status = match ($outcome->status) {
            McpInvocationResult::OK => ToolResult::OK,
            McpInvocationResult::DENIED => ToolResult::DENIED,
            McpInvocationResult::INTERNAL => ToolResult::INTERNAL,
            default => ToolResult::TOOL_ERROR,
        };
        if ($status === ToolResult::OK && !$outcome->isOk()) {
            $status = ToolResult::TOOL_ERROR;
        }
        return new ToolResult($outcome->text(), $status);
    }
}
