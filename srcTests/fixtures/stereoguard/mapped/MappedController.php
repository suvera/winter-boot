<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\mapped;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use winterBootTests\fixtures\stereoguard\attr\GuardAttr;

#[RestController]
class MappedController {
    #[GetMapping(path: '/guarded')]
    #[GuardAttr]
    public function guarded(): array {
        return [];
    }
}
