<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\openapiapp\routeclash;

use dev\winterframework\stereotype\WinterBootApplication;

/** The application already serves /openapi.json: WINTER-OPENAPI-0009. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\openapiapp\\routeclash', __DIR__]]
)]
class RouteClashApp {
}
