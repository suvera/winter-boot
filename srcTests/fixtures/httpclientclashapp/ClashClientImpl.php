<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientclashapp;

use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

/** An application bean already provides the interface. */
#[Service]
class ClashClientImpl implements ClashClient {
    public function get(): array {
        return [];
    }
}
