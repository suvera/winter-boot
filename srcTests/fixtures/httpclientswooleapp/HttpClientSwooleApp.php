<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientswooleapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for HttpExchangeSwooleTest (doc 08 §8): a client calling the server itself. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\httpclientswooleapp', __DIR__]]
)]
class HttpClientSwooleApp {
}
