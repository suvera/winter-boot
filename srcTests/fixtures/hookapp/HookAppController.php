<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use winterBootTests\fixtures\hookapp\module\NeedsHookModule;
use winterBootTests\Fixtures\Hooks\HookCaller;

#[RestController]
class HookAppController {
    #[GetMapping(path: '/api/ping')]
    #[McpTool(description: 'Pings as the caller.', name: 'ping_api')]
    public function ping(HookCaller $caller): array {
        return ['pong' => $caller->name];
    }

    #[GetMapping(path: '/labelled')]
    #[HookLabel('needs-an-argument')]
    public function labelled(): array {
        return ['labelled' => true];
    }

    #[GetMapping(path: '/other')]
    #[NeedsHookModule]
    public function other(): array {
        return ['ok' => true];
    }
}
