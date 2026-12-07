<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;

/** A rate limit without a configured store stops a normal boot (RATE-0007), not a headless one. */
#[RestController]
class LimitedController {
    #[GetMapping(path: '/limited')]
    #[RateLimited(limit: 5, windowSeconds: 60)]
    public function limited(): array {
        return [];
    }
}
