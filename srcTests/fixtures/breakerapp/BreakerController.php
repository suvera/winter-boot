<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\breakerapp;

use dev\winterframework\resilience\circuitbreaker\CircuitBreakerRegistry;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\RequestParam;

#[RestController]
class BreakerController {
    #[Autowired]
    private PaymentClient $client;

    #[Autowired]
    private CircuitBreakerRegistry $breakers;

    #[GetMapping(path: '/cb/charge')]
    public function charge(#[RequestParam] int $fail = 0): array {
        return ['r' => $this->client->charge($fail === 1)];
    }

    #[GetMapping(path: '/cb/refund')]
    public function refund(): array {
        return ['r' => $this->client->refund()];
    }

    #[GetMapping(path: '/cb/quote')]
    public function quote(#[RequestParam] int $fail = 0): array {
        return ['r' => $this->client->quote($fail === 1)];
    }

    #[GetMapping(path: '/cb/retried')]
    public function retried(#[RequestParam] int $fail = 0): array {
        try {
            return ['r' => $this->client->retried($fail === 1), 'attempts' => $this->client->attempts];
        } catch (\RuntimeException $e) {
            return ['r' => 'error: ' . $e->getMessage(), 'attempts' => $this->client->attempts];
        }
    }

    #[GetMapping(path: '/cb/stock')]
    public function stock(#[RequestParam] int $fail = 0): array {
        try {
            return ['r' => $this->client->stock($fail === 1)];
        } catch (\RuntimeException $e) {
            return ['r' => 'error: ' . $e->getMessage()];
        }
    }

    #[GetMapping(path: '/cb/state')]
    public function state(): array {
        $out = [];
        foreach ($this->breakers->all() as $name => $h) {
            $out[$name] = $h->getState()->name;
        }
        ksort($out);
        $out['pid'] = getmypid();
        return $out;
    }
}
