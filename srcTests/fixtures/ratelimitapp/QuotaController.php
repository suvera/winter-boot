<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\ResponseEntity;

/** Calls QuotaService, which inherits a limited method from AbstractQuota. */
#[RestController]
class QuotaController {
    #[Autowired]
    private QuotaService $service;

    #[GetMapping(path: '/rl/svc-quota')]
    public function svcQuota(): array {
        return ['q' => $this->service->quota()];
    }

    #[GetMapping(path: '/rl/pair')]
    public function pair(#[RequestParam] string $who): array {
        return ['r' => $this->service->pair($who)];
    }

    #[GetMapping(path: '/rl/entity')]
    #[\dev\winterframework\resilience\stereotype\RateLimited(name: 'entity', limit: 5, windowSeconds: 60)]
    #[McpTool(description: 'Returns an entity.', name: 'entity_tool')]
    public function entity(): ResponseEntity {
        return ResponseEntity::ok()->withJson(['entity' => true])->withHeader('X-Own', 'yes');
    }
}
