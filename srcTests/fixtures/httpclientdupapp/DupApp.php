<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientdupapp;

use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\httpclientdupapp', __DIR__]]
)]
class DupApp {
}
