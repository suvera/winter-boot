<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[HttpExchange(url: 'http://quotes.test', client: 'quotes')]
interface QuoteClient {
    #[GetExchange('/price')]
    public function price(): int;
}
