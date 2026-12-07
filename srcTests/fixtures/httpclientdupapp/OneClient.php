<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientdupapp;

use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[HttpExchange(url: 'http://one.test')]
interface OneClient {
    #[GetExchange('/a')]
    public function get(): array;
}
