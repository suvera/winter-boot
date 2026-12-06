<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\Service;
use winterBootTests\Fixtures\Hooks\HookCaller;
use winterBootTests\Fixtures\Hooks\HookTenant;

#[Service]
class HookAppTools {
    #[McpTool(description: 'Greets the caller.', name: 'greet_caller')]
    public function greet(HookCaller $caller, HookTenant $tenant, string $greeting = 'hi'): array {
        return ['text' => $greeting . ' ' . $caller->name . '@' . $tenant->id];
    }
}
