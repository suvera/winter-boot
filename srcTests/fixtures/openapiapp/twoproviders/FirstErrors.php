<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\twoproviders;

use dev\winterframework\openapi\DefaultErrorResponseSchemaProvider;
use dev\winterframework\openapi\ErrorResponseSchemaProvider;
use dev\winterframework\stereotype\Component;

#[Component]
class FirstErrors implements ErrorResponseSchemaProvider {
    public function errorResponse(int $status): array {
        return (new DefaultErrorResponseSchemaProvider())->errorResponse($status);
    }

    public function components(): array {
        return (new DefaultErrorResponseSchemaProvider())->components();
    }
}
