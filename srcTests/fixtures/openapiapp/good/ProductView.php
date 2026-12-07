<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\stereotype\openapi\Schema;

/** A DTO with a class-level #[Schema] and a required constructor argument: never a bean. */
#[Schema(name: 'Product', description: 'A product as the API returns it')]
class ProductView {
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}
