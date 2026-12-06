<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\retryapp\good;

use dev\winterframework\stereotype\Service;

#[Service]
class PricingService extends AbstractPricing {
    public function cached(\Throwable $e, string $sku): string {
        return 'cached ' . $sku;
    }
}
