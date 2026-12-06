<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\retryapp\good;

use dev\winterframework\resilience\stereotype\Retryable;

abstract class AbstractPricing {
    #[Retryable(maxAttempts: 2, backoffMs: 1, fallbackMethod: 'cached')]
    public function price(string $sku): string {
        throw new \RuntimeException('down');
    }
}
