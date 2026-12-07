<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\twoproviders;

use dev\winterframework\stereotype\WinterBootApplication;

/** Two ErrorResponseSchemaProvider beans: WINTER-OPENAPI-0007. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\openapiapp\\twoproviders', __DIR__]]
)]
class TwoProvidersApp {
}
