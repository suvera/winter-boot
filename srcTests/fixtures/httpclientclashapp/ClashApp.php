<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientclashapp;

use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\httpclientclashapp', __DIR__]]
)]
class ClashApp {
}
