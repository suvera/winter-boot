<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\resilience\ratelimit\KeySource;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\stereotype\Service;

#[Service]
class RateService {
    /** @var array<string, int> */
    private array $calls = [];

    #[RateLimited(name: 'export', limit: 1, windowSeconds: 60, key: KeySource::ARGUMENT, keyExpression: '#{tenant}')]
    public function exportFor(string $tenant): string {
        $this->calls[$tenant] = ($this->calls[$tenant] ?? 0) + 1;
        return 'exported ' . $tenant;
    }

    public function counted(string $tenant): int {
        return $this->calls[$tenant] ?? 0;
    }
}
