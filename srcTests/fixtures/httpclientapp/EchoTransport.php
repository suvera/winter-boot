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

/** Records every request and answers with the request's own headers as JSON. */
final class EchoTransport implements RestClientTransport {
    /** @var list<array{url: string, headers: array<string, string>}> */
    public static array $sent = [];

    public function request(string $method, string $url, array $headers, ?string $body, float $timeout, float $connectTimeout): array {
        self::$sent[] = ['url' => $url, 'headers' => $headers];
        return ['status' => 200, 'headers' => ['Content-Type' => ['application/json']],
            'body' => (string)json_encode(['url' => $url, 'headers' => $headers])];
    }
}
