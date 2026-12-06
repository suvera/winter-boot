<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\resilience\stereotype\RateLimited;

/** An unnamed limit on an inherited method: one limit, named after this class. */
abstract class AbstractQuota {
    #[RateLimited(limit: 2, windowSeconds: 60, key: \dev\winterframework\resilience\ratelimit\KeySource::GLOBAL)]
    public function quota(): string {
        return 'q';
    }
}
