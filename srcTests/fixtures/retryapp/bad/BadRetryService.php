<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\retryapp\bad;

use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\Service;

#[Service]
class BadRetryService {
    #[Retryable(fallbackMethod: 'priceLater')]
    public function price(string $sku): string {
        return 'p';
    }

    // Typo: the attribute names priceLater.
    public function priceLatr(\Throwable $e, string $sku): string {
        return 'later';
    }
}
