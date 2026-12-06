<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\resilience\ratelimit\KeySource;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\stereotype\Service;

#[Service]
class QuotaService extends AbstractQuota {
    // Two limits on one service method, through the native AOP: both must allow the call.
    #[RateLimited(name: 'pair-a', limit: 3, windowSeconds: 60, key: KeySource::GLOBAL)]
    #[RateLimited(name: 'pair-b', limit: 1, windowSeconds: 60, key: KeySource::ARGUMENT, keyExpression: '#{who}')]
    public function pair(string $who): string {
        return 'pair ' . $who;
    }
}
