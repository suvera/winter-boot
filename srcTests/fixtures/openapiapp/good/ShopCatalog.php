<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\openapi\Schema;

/** #[Schema] on a #[Component]: still a bean (ShopController autowires it). */
#[Component]
#[Schema(name: 'Catalog')]
class ShopCatalog {
    public function name(): string {
        return 'catalog';
    }
}
