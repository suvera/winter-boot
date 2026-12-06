<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\resilience\retry\RetryContext;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use Swoole\Coroutine;

#[RestController]
class ResilienceController {
    #[Autowired]
    private ResilienceService $service;

    #[Autowired]
    private RetryTemplate $retryTemplate;

    #[GetMapping(path: '/rz/retry/{key}/{failures}')]
    public function retry(#[PathVariable] string $key, #[PathVariable] int $failures): array {
        return [
            'result' => $this->service->flaky($key, $failures),
            'attempts' => $this->service->attempts[$key],
            'listener' => ResilienceRetryListener::$retries,
        ];
    }

    #[GetMapping(path: '/rz/template')]
    public function template(): array {
        $out = $this->retryTemplate->execute(
            fn(RetryContext $c) => $c->getAttempt() < 2 ? throw new \RuntimeException('x') : 'attempt ' . $c->getAttempt(),
            RetryPolicy::builder()->maxAttempts(3)->fixedBackoff(1)->build(),
            'fixture-template'
        );
        return ['result' => $out, 'listener' => ResilienceRetryListener::$retries['fixture-template'] ?? 0];
    }

    #[GetMapping(path: '/rz/limited')]
    #[ConcurrencyLimit(limit: 1, name: 'rz-limited')]
    public function limited(): string {
        Coroutine::sleep(0.3);
        return 'in';
    }
}
