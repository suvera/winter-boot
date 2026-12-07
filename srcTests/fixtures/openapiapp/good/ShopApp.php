<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\good;

use dev\winterframework\stereotype\WinterBootApplication;

/** OpenAPI export fixture: extension beans found by scanning. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\openapiapp\\good', __DIR__]]
)]
class ShopApp {
}
