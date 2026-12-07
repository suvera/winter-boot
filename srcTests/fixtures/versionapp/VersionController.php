<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\versionapp;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\version\ApiVersion;
use Swoole\Coroutine;

#[RestController]
class VersionController {
    #[GetMapping(path: '/avs/orders/{id}', version: '1.0+')]
    public function v1(#[PathVariable] int $id, ApiVersion $version): array {
        // Yield, so other requests run in between on this worker.
        Coroutine::sleep(0.001 * ($id % 7));
        return ['h' => 'v1', 'id' => $id, 'v' => (string)$version];
    }

    #[GetMapping(path: '/avs/orders/{id}', version: '2.0+')]
    public function v2(#[PathVariable] int $id, ApiVersion $version): array {
        Coroutine::sleep(0.001 * ($id % 5));
        return ['h' => 'v2', 'id' => $id, 'v' => (string)$version];
    }
}
