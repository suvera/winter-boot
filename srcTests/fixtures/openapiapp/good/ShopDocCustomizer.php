<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\openapi\OpenApiCustomizer;
use dev\winterframework\stereotype\Service;

#[Service]
class ShopDocCustomizer implements OpenApiCustomizer {
    public function customize(array $document, string $documentName): array {
        $document['x-shop'] = $documentName;
        return $document;
    }
}
