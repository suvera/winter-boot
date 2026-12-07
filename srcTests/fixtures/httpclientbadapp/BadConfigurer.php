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

#[Configuration]
class BadConfigurer implements HttpClientGroupConfigurer {
    public function configure(string $group, RestTemplate $template, HttpClientGroupSpec $spec): void {
        if (getenv('WB_BAD_BASEURL') === '1') {
            $spec->setBaseUrl('ftp://nope.test');
        }
    }
}
