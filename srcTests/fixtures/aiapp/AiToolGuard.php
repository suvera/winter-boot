<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\mcp\exception\McpToolDeniedException;
use dev\winterframework\mcp\McpToolContext;
use dev\winterframework\mcp\McpToolDefinition;
use dev\winterframework\mcp\McpToolInterceptor;
use dev\winterframework\stereotype\Component;
use dev\winterframework\web\http\HttpRequest;
use Throwable;

/** Hides admin.* unless X-Admin is sent; denies every refund. */
#[Component]
class AiToolGuard implements McpToolInterceptor {
    public static array $seen = [];

    public function isVisible(McpToolDefinition $tool, HttpRequest $request): bool {
        return !str_starts_with($tool->name, 'admin.') || $request->getFirstHeader('X-Admin') === 'yes';
    }

    public function beforeCall(McpToolDefinition $tool, McpToolContext $ctx): void {
        self::$seen[] = $tool->name;
        if ($tool->name === 'order.refund') {
            throw new McpToolDeniedException('refunds need a human');
        }
    }

    public function afterCall(McpToolDefinition $tool, McpToolContext $ctx, ?Throwable $error): void {
    }
}
