<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\HttpClient\Invalid;

use dev\winterframework\cache\stereotype\Cacheable;
use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\stereotype\web\client\PatchExchange;
use dev\winterframework\stereotype\web\client\PostExchange;
use dev\winterframework\stereotype\web\client\DeleteExchange;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;

#[HttpExchange(url: 'http://h.test')]
abstract class NotInterface {
}

#[HttpExchange(url: 'http://h.test')]
interface MissingAttr {
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface PathMismatch {
    #[GetExchange('/{a}/{b}')]
    public function get(#[PathVariable] string $a): array;
}

#[HttpExchange(url: 'http://h.test')]
interface PathExtra {
    #[GetExchange('/{a}')]
    public function get(#[PathVariable] string $a, #[PathVariable] string $b): array;
}

#[HttpExchange(url: 'http://h.test')]
interface DotSegments {
    #[GetExchange('/a/../b')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface EncodedDotSegments {
    #[GetExchange('/a/%2e%2e/b')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface QueryInTemplate {
    #[GetExchange('/a?x=1')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface DoubleSlash {
    #[GetExchange('//evil.test/a')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface AbsoluteMethodUrl {
    #[GetExchange('https://evil.test/a')]
    public function get(): array;
}

#[HttpExchange(url: 'http://user:pw@h.test')]
interface UserInfoBase {
    #[GetExchange('/a')]
    public function get(): array;
}

#[HttpExchange(url: 'ftp://h.test')]
interface FtpBase {
    #[GetExchange('/a')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface BodyOnGet {
    #[GetExchange('/a')]
    public function get(#[RequestBody] array $body): array;
}

#[HttpExchange(url: 'http://h.test')]
interface BodyOnDelete {
    #[DeleteExchange('/a')]
    public function del(#[RequestBody] array $body): void;
}

#[HttpExchange(url: 'http://h.test')]
interface FormAndBody {
    #[PostExchange('/a')]
    public function post(#[RequestParam(source: 'post')] string $f, #[RequestBody] array $body): void;
}

#[HttpExchange(url: 'http://h.test')]
interface UnionReturn {
    #[GetExchange('/a')]
    public function get(): array|string;
}

#[HttpExchange(url: 'http://h.test')]
interface MixedReturn {
    #[GetExchange('/a')]
    public function get(): mixed;
}

#[HttpExchange(url: 'http://h.test')]
interface GeneratorReturn {
    #[GetExchange('/a')]
    public function get(): \Generator;
}

#[HttpExchange(url: 'http://h.test')]
interface ByRef {
    #[GetExchange('/a')]
    public function get(#[RequestParam] string &$x): array;
}

#[HttpExchange(url: 'http://h.test')]
interface Variadic {
    #[GetExchange('/a')]
    public function get(#[RequestParam] string ...$x): array;
}

#[HttpExchange(url: 'http://h.test')]
interface StaticMethod {
    #[GetExchange('/a')]
    public static function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface WithCircuitBreaker {
    #[GetExchange('/a')]
    #[CircuitBreaker]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface WithCacheable {
    #[GetExchange('/a')]
    #[Cacheable(cacheNames: ['x'])]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface RetryOnPost {
    #[PostExchange('/a')]
    #[Retryable]
    public function post(): void;
}

#[HttpExchange(url: 'http://h.test')]
interface RetryOnIdempotentPatch {
    #[PatchExchange('/a', idempotent: true)]
    #[Retryable]
    public function patch(): void;
}

#[HttpExchange(url: 'http://h.test')]
interface RetryWithFallback {
    #[GetExchange('/a')]
    #[Retryable(fallbackMethod: 'other')]
    public function get(): array;
}

#[HttpExchange(url: '${missing.key}')]
interface MissingProperty {
    #[GetExchange('/a')]
    public function get(): array;
}

#[HttpExchange(url: 'http://h.test')]
interface UnboundParam {
    #[GetExchange('/a')]
    public function get(string $x): array;
}

#[HttpExchange(url: 'http://h.test')]
interface ObjectDefault {
    #[GetExchange('/a')]
    public function get(#[RequestParam] ?string $x = null, \DateTimeImmutable $d = new \DateTimeImmutable()): array;
}

#[HttpExchange(url: 'http://h.test')]
interface CancellableClient {
    #[GetExchange('/a')]
    public function get(?\dev\winterframework\util\concurrent\CancellationToken $cancel = null): array;
}
