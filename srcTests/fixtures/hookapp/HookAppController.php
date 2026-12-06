<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use winterBootTests\fixtures\hookapp\module\NeedsHookModule;
use winterBootTests\Fixtures\Hooks\HookCaller;

#[RestController]
class HookAppController {
    #[GetMapping(path: '/api/ping')]
    public function ping(HookCaller $caller): array {
        return ['pong' => $caller->name];
    }

    #[GetMapping(path: '/other')]
    #[NeedsHookModule]
    public function other(): array {
        return ['ok' => true];
    }
}
