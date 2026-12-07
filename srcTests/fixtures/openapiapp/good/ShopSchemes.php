<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\openapi\SecuritySchemeProvider;
use dev\winterframework\stereotype\Component;

#[Component]
class ShopSchemes implements SecuritySchemeProvider {
    public function securitySchemes(): array {
        return ['bearer' => ['type' => 'http', 'scheme' => 'bearer']];
    }

    public function defaultRequirements(): array {
        return [['bearer' => []]];
    }
}
