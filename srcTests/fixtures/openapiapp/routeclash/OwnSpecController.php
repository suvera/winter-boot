<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\routeclash;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;

#[RestController]
class OwnSpecController {
    #[GetMapping(path: 'openapi.json')]
    public function spec(): string {
        return '{}';
    }
}
