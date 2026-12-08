<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\HttpClient\Proxy;

use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\stereotype\web\RequestParam;

#[HttpExchange(url: 'http://h.test')]
interface SignatureClient {
    public const LIMIT = 10;

    #[GetExchange('/a')]
    public function defaults(
        #[RequestParam] int $limit = self::LIMIT,
        #[RequestParam] ?string $q = null,
        #[RequestParam] float $ratio = 1.0,
        #[RequestParam] array $tags = ['a', 'b'],
        #[RequestParam] int $max = PHP_INT_MAX,
    ): ?array;

    #[GetExchange('/v')]
    public function nothing(): void;

    #[GetExchange('/s')]
    public function self(): string;
}

#[HttpExchange(url: 'http://h.test')]
interface NewlineDefaultsClient {
    #[GetExchange('/n')]
    public function send(
        #[RequestParam] string $note = "a\nb\r\tc",
        #[RequestParam] array $tags = ["x\ny", 'k' => ['z' => "1\n2"]],
    ): ?array;
}
