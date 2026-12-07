<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientclashapp;

use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[HttpExchange(url: 'http://h.test')]
interface ClashClient {
    #[GetExchange('/a')]
    public function get(): array;
}
