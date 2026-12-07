<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientbadapp;

use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\exchange\HttpClientGroupConfigurer;
use dev\winterframework\web\client\exchange\HttpClientGroupSpec;

#[HttpExchange(client: 'remote')]
interface RemoteClient {
    #[GetExchange('/a')]
    public function get(): array;
}
