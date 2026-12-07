<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\stereotype\openapi\SecurityRequirement;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;

#[RestController]
class ShopController {
    /** Read one product. */
    #[GetMapping(path: 'products/{id}')]
    public function product(#[PathVariable] int $id): string {
        return 'p' . $id;
    }

    #[GetMapping(path: 'status')]
    #[SecurityRequirement('')]
    public function status(): string {
        return 'ok';
    }
}
