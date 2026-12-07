<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\openapi\ApiResponse;
use dev\winterframework\stereotype\openapi\Operation;
use dev\winterframework\stereotype\openapi\SecurityRequirement;
use dev\winterframework\stereotype\openapi\Tag;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;

#[RestController]
#[Tag('shop', 'Shop operations')]
class ShopController {
    #[Autowired]
    private ShopCatalog $catalog;

    /** Read one product. */
    #[GetMapping(path: 'products/{id}')]
    public function product(#[PathVariable] int $id): string {
        return 'p' . $id;
    }

    #[GetMapping(path: 'products/{id}/view')]
    #[Operation(operationId: 'viewProduct')]
    #[ApiResponse(200, type: ProductView::class)]
    #[ApiResponse(404, description: 'No such product')]
    public function view(#[PathVariable] int $id): ResponseEntity {
        return ResponseEntity::ok()->withJson(get_object_vars(new ProductView($id, 'p' . $id)));
    }

    #[GetMapping(path: 'catalog')]
    public function catalog(): string {
        return $this->catalog->name();
    }

    #[GetMapping(path: 'status')]
    #[SecurityRequirement('')]
    public function status(): string {
        return 'ok';
    }
}
