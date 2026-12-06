<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\resilience\ratelimit\KeySource;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;

#[RestController]
class RateController {
    #[Autowired]
    private RateService $service;

    #[GetMapping(path: '/rl/ping')]
    #[RateLimited(limit: 2, windowSeconds: 60)]
    public function ping(): array {
        return ['pong' => true, 'pid' => getmypid()];
    }

    #[PostMapping(path: '/rl/body')]
    #[RateLimited(name: 'body', limit: 1, windowSeconds: 60)]
    public function body(#[RequestBody] RateBody $b): array {
        return ['name' => $b->name];
    }

    // Per-IP first, then per user (X-User): a request the IP limit refuses is not charged to the user.
    #[GetMapping(path: '/rl/two')]
    #[RateLimited(name: 'two-ip', limit: 1, windowSeconds: 60)]
    #[RateLimited(name: 'two-user', limit: 2, windowSeconds: 60, key: KeySource::HEADER, keyHeader: 'X-User')]
    public function two(): array {
        return ['ok' => true];
    }

    #[GetMapping(path: '/rl/principal')]
    #[RateLimited(name: 'per-user', limit: 1, windowSeconds: 60, key: KeySource::PRINCIPAL)]
    public function principal(): array {
        return ['ok' => true];
    }

    #[GetMapping(path: '/rl/tenant')]
    public function tenant(#[RequestParam] string $t): array {
        return ['export' => $this->service->exportFor($t), 'count' => $this->service->counted($t)];
    }

    #[GetMapping(path: '/rl/free')]
    public function free(): array {
        return ['free' => true, 'pid' => getmypid()];
    }
}
