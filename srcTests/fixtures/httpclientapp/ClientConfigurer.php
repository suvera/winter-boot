<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientapp;

use dev\winterframework\stereotype\Bean;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Configuration;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\client\RestClientTransport;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientGroupConfigurer;
use dev\winterframework\web\client\exchange\HttpClientGroupSpec;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;

#[Configuration]
class ClientConfigurer implements HttpClientGroupConfigurer {
    public static array $calls = [];

    public function configure(string $group, RestTemplate $template, HttpClientGroupSpec $spec): void {
        self::$calls[] = $group;
        if ($group === 'local') {
            $spec->addInterceptor(new class implements HttpClientInterceptor {
                public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
                    return $next->execute($request->withHeader('X-Configured', 'yes'));
                }
            });
        }
    }
}
