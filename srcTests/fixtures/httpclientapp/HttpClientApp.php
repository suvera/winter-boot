<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for HttpExchangeBeanTest (doc 08), booted by fixtures/boot-app.php. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\httpclientapp', __DIR__]]
)]
class HttpClientApp {
}
