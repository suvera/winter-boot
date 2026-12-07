<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\HttpClient;

use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\stereotype\web\client\DeleteExchange;
use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HeadExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;
use dev\winterframework\stereotype\web\client\PostExchange;
use dev\winterframework\stereotype\web\client\PutExchange;
use dev\winterframework\stereotype\web\client\ResponseBody;
use dev\winterframework\stereotype\web\client\StreamExchange;
use dev\winterframework\stereotype\web\CookieValue;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestHeader;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\client\StreamExchangeResult;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\ResponseEntity;

final class Repo {
    public int $id = 0;
    #[JsonProperty(name: 'full_name')]
    public string $fullName = '';
    public bool $private = false;
}

final class NewIssue {
    public function __construct(
        #[JsonProperty(name: 'issue_title')]
        public string $title,
        public string $body = '',
        /** @var list<string> */
        public array $labels = [],
    ) {
    }
}

enum Visibility: string {
    case PUBLIC = 'public';
    case PRIVATE = 'private';
}

#[HttpExchange(url: '/repos', client: 'github', headers: ['X-Class' => 'c', 'X-Shared' => 'class'])]
interface GitHubClient {

    #[GetExchange('/{owner}/{repo}')]
    public function getRepo(#[PathVariable] string $owner, #[PathVariable] string $repo): Repo;

    #[GetExchange('/{owner}/{repo}', nullOn404: true)]
    public function findRepo(#[PathVariable] string $owner, #[PathVariable] string $repo): ?Repo;

    #[GetExchange('/{owner}/{repo}')]
    public function findRepoStrict(#[PathVariable] string $owner, #[PathVariable] string $repo): ?Repo;

    #[PostExchange('/{owner}/{repo}/issues', headers: ['X-Shared' => 'method'])]
    #[ResponseBody('array{number: int}')]
    public function createIssue(
        #[PathVariable] string $owner,
        #[PathVariable] string $repo,
        #[RequestBody] NewIssue $issue,
        #[RequestHeader('X-Request-Id', required: false)] ?string $requestId = null,
    ): ResponseEntity;

    /** @return list<Repo> */
    #[GetExchange('/{owner}', accept: ['application/vnd.test+json'])]
    public function list(
        #[PathVariable] string $owner,
        #[RequestParam(name: 'per_page')] int $perPage = 30,
        #[RequestParam] ?string $sort = null,
        #[RequestParam] bool $archived = false,
        #[RequestParam] array $topics = [],
        #[CookieValue('session id')] ?string $session = null,
    ): array;

    /** @return array<string, Repo> */
    #[GetExchange('/by-name')]
    public function byName(): array;

    #[GetExchange('/count')]
    public function count(): int;

    #[GetExchange('/visibility')]
    public function visibility(): Visibility;

    #[GetExchange('/raw')]
    public function raw(): string;

    #[GetExchange('/plain')]
    public function plain(): array;

    #[DeleteExchange('/{owner}/{repo}/subscription')]
    public function unwatch(#[PathVariable] string $owner, #[PathVariable] string $repo): void;

    #[HeadExchange('/{owner}')]
    public function head(#[PathVariable] string $owner): HttpHeaders;

    #[PostExchange('/form')]
    public function form(#[RequestParam(source: 'post')] string $name, #[RequestParam(source: 'post')] bool $flag): void;

    #[PutExchange('/text')]
    public function text(#[RequestBody] string $text): void;

    #[GetExchange('/v/{v}')]
    public function byEnum(#[PathVariable] Visibility $v, #[RequestHeader] array $extra = []): void;

    #[GetExchange('/retry')]
    #[Retryable(maxAttempts: 3, backoffMs: 0, jitter: 0.0)]
    public function retried(): array;

    #[GetExchange('/retry-entity')]
    #[Retryable(maxAttempts: 3, backoffMs: 0, jitter: 0.0)]
    public function retriedNullable(): ?array;

    #[PostExchange('/chat')]
    #[StreamExchange(decoder: 'sse')]
    public function chat(#[RequestBody] array $request, callable $onEvent, ?CancellationToken $cancel = null): StreamExchangeResult;

    #[PostExchange('/chat-retry', idempotent: true)]
    #[StreamExchange(decoder: 'raw')]
    #[Retryable(maxAttempts: 3, backoffMs: 0, jitter: 0.0)]
    public function chatRetried(callable $onChunk): StreamExchangeResult;
}

#[HttpExchange(url: 'https://other.example.com/x', client: 'github')]
interface OtherHostClient {
    #[GetExchange('/y')]
    public function get(): array;
}

#[HttpExchange(url: '${test.http.base}/api')]
interface PlaceholderClient {
    #[GetExchange('/ping')]
    public function ping(): string;
}
