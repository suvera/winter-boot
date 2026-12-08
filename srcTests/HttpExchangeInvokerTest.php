<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/httpclient/GitHubFixtures.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\test\web\client\HttpExchangeTestFactory;
use dev\winterframework\test\web\client\RecordingTransport;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\client\HttpServerErrorException;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestClientTimeoutException;
use dev\winterframework\web\client\RestRequestCustomizer;
use dev\winterframework\web\client\RestRequestSpec;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ExchangeMethodFactory;
use dev\winterframework\web\client\exchange\interceptor\ClientMetricsInterceptor;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientGroupConfigurer;
use dev\winterframework\web\client\exchange\HttpClientGroupSpec;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;
use dev\winterframework\web\client\exchange\HttpExchangeErrorMapper;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\sse\SseEvent;
use Throwable;
use winterBootTests\Fixtures\HttpClient\GitHubClient;
use winterBootTests\Fixtures\HttpClient\NewIssue;
use winterBootTests\Fixtures\HttpClient\OtherHostClient;
use winterBootTests\Fixtures\HttpClient\Visibility;
use winterBootTests\Support\TestCase;

final class DomainNotFound extends \RuntimeException {
}

/** Doc 08 §6.2-§6.8 through a RecordingTransport: requests, mapping, errors, chain, retries, streams. */
final class HttpExchangeInvokerTest extends TestCase {

    /** @var int[] */
    private array $sleeps = [];

    private function client(RecordingTransport $t, array $group = [], array $configurers = [], ?\Closure $current = null): GitHubClient {
        $this->sleeps = [];
        $retry = new RetryPolicyRegistry();
        $retry->setExecutor(new RetryExecutor(function (int $ms): void {
            $this->sleeps[] = $ms;
        }));
        /** @var GitHubClient */
        return HttpExchangeTestFactory::create(GitHubClient::class, $t, 'https://api.test', $group, [], $configurers, $retry, $current);
    }

    private function configurer(callable $fn): HttpClientGroupConfigurer {
        return new class($fn) implements HttpClientGroupConfigurer {
            /** @var callable */
            private $fn;

            public function __construct(callable $fn) {
                $this->fn = $fn;
            }

            public function configure(string $group, RestTemplate $template, HttpClientGroupSpec $spec): void {
                ($this->fn)($group, $template, $spec);
            }
        };
    }

    private function interceptor(callable $fn): HttpClientInterceptor {
        return new class($fn) implements HttpClientInterceptor {
            /** @var callable */
            private $fn;

            public function __construct(callable $fn) {
                $this->fn = $fn;
            }

            public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
                return ($this->fn)($request, $next);
            }
        };
    }

    private function thrown(callable $fn): Throwable {
        try {
            $fn();
        } catch (Throwable $e) {
            return $e;
        }
        throw new \LogicException('nothing thrown');
    }

    public function testUrlQueryHeadersCookiesBuilt(): void {
        $t = (new RecordingTransport())->respondJson(200, [])->respondJson(200, [])->respond(204)->respond(204);
        $c = $this->client($t, ['headers.X-Group' => 'g', 'headers.X-Class' => 'group-loses']);
        // Named arguments: a skipped parameter before the last passed one is sent with its default.
        $c->list('ac me/x', sort: 'stars', archived: true, topics: ['a', 'b'], session: 'v;1');
        $r = $t->getRequests()[0];
        $this->assertSame('GET', $r->method);
        $this->assertSame('https://api.test/repos/ac%20me%2Fx?per_page=30&sort=stars&archived=true&topics%5B0%5D=a&topics%5B1%5D=b', $r->url);
        $this->assertSame('application/vnd.test+json', $r->header('Accept'));
        $this->assertSame('g', $r->header('X-Group'));
        $this->assertSame('c', $r->header('X-Class'), 'class headers win over group headers');
        $this->assertSame('session%20id=v%3B1', $r->header('Cookie'));
        // per_page has a default the caller did not pass: not sent; an explicit value is.
        $c->list('o', 50);
        $this->assertSame('https://api.test/repos/o?per_page=50', $t->getRequests()[1]->url);
        $c->byEnum(Visibility::PRIVATE, ['X-A' => 'a', 'X-B' => ['1', '2']]);
        $this->assertSame('https://api.test/repos/v/private', $t->getRequests()[2]->url);
        $this->assertSame('1, 2', $t->getRequests()[2]->header('X-B'));
        $c->text("plain body");
        $this->assertSame('plain body', $t->getRequests()[3]->body);
        $this->assertSame('text/plain; charset=utf-8', $t->getRequests()[3]->header('Content-Type'));
    }

    public function testDotSegmentPathVariableRefused(): void {
        $t = new RecordingTransport();
        $c = $this->client($t);
        $e = $this->thrown(fn() => $c->list('..'));
        $this->assertSame('WINTER-REST-0010', $e->getWinterErrorCode()->value, $e::class . ': ' . $e->getMessage());
        $this->assertSame([], $t->getRequests(), 'nothing sent');
    }

    public function testJsonBodyUsesJsonPropertyNames(): void {
        $t = (new RecordingTransport())->respondJson(201, ['number' => 7], ['X-Req' => 'r']);
        $c = $this->client($t);
        $res = $c->createIssue('o', 'r', new NewIssue('Bug', labels: ['x']), 'req-1');
        $this->assertSame(201, $res->getStatus()->getValue());
        $this->assertSame(['number' => 7], $res->getBody());
        $r = $t->lastRequest();
        $this->assertSame('POST', $r->method);
        $this->assertSame('{"issue_title":"Bug","body":"","labels":["x"]}', $r->body);
        $this->assertSame('application/json', $r->header('Content-Type'));
        $this->assertSame('req-1', $r->header('X-Request-Id'));
        $this->assertSame('method', $r->header('X-Shared'));
    }

    public function testFormBody(): void {
        $t = (new RecordingTransport())->respond(204);
        $this->client($t)->form('a b&c', false);
        $this->assertSame('name=a+b%26c&flag=false', $t->lastRequest()->body);
        $this->assertSame('application/x-www-form-urlencoded', $t->lastRequest()->header('Content-Type'));
    }

    public function testReturnMappingDtoListMapEnumScalarString(): void {
        $t = (new RecordingTransport())
            ->respondJson(200, [['id' => 1, 'full_name' => 'a/b'], ['id' => 2, 'full_name' => 'c/d']])
            ->respondJson(200, ['x' => ['id' => 3, 'full_name' => 'e/f']])
            ->respond(200, '42')
            ->respond(200, '"private"')
            ->respond(200, 'raw text')
            ->respond(200, '')
            ->respond(200, '', ['X-Total' => '9'])
            ->respond(200, '"zq-unknown"')
            ->respond(200, '{"zq_field": 1}')
            ->respond(200, '"zq-text"');
        $c = $this->client($t);
        $list = $c->list('o');
        $this->assertSame(['a/b', 'c/d'], array_map(fn($r) => $r->fullName, $list));
        $this->assertSame('e/f', $c->byName()['x']->fullName);
        $this->assertSame(42, $c->count());
        $this->assertSame(Visibility::PRIVATE, $c->visibility());
        $this->assertSame('raw text', $c->raw());
        $this->assertSame([], $c->plain());
        $h = $c->head('o');
        $this->assertTrue($h instanceof HttpHeaders);
        $this->assertSame('9', $h->getFirst('X-Total'));
        foreach ([fn() => $c->visibility(), fn() => $c->list('o'), fn() => $c->count()] as $fn) {
            $e = $this->thrown($fn);
            $this->assertTrue($e instanceof RestClientException, $e::class);
            $this->assertSame('WINTER-HTTPCL-0020', ErrorCodes::codeOf($e), $e->getMessage());
            $this->assertFalse(str_contains($e->getMessage(), 'zq'), 'body in message: ' . $e->getMessage());
        }
    }

    public function testNullableReturnNullOn204And404OnlyWithNullOn404(): void {
        $t = (new RecordingTransport())->respond(404, '{"message":"Not Found"}')->respond(204)->respond(404, '{}');
        $c = $this->client($t);
        $this->assertNull($c->findRepo('a', 'gone'));
        $this->assertNull($c->findRepoStrict('a', 'empty'));
        $e = $this->thrown(fn() => $c->findRepoStrict('a', 'gone'));
        $this->assertTrue($e instanceof HttpClientErrorException, $e::class);
        $this->assertSame(404, $e->getStatusCode());
    }

    public function testErrorsMapToHttpClientAndServerExceptionsWithoutBodyInMessage(): void {
        $t = (new RecordingTransport())->respond(400, 'SECRET-BODY')->respond(500, 'SECRET-BODY');
        $c = $this->client($t);
        $e = $this->thrown(fn() => $c->getRepo('a', 'b'));
        $this->assertTrue($e instanceof HttpClientErrorException);
        $this->assertSame('SECRET-BODY', $e->getResponseBody());
        $this->assertFalse(str_contains($e->getMessage(), 'SECRET'));
        $this->assertSame('WINTER-REST-0003', ErrorCodes::codeOf($e));
        $e = $this->thrown(fn() => $c->getRepo('a', 'b'));
        $this->assertTrue($e instanceof HttpServerErrorException);
        $this->assertSame('WINTER-REST-0004', ErrorCodes::codeOf($e));
        $this->assertTrue(str_contains($e->getMessage(), 'GET https://api.test/repos/a/b'), $e->getMessage());
    }

    public function testThrowOnErrorFalseGivesTheErrorEntity(): void {
        $t = (new RecordingTransport())->respond(422, '{"err":1}');
        // Every method of a throwOnError: false group must return ResponseEntity.
        $e = $this->thrown(fn() => $this->client($t, ['throwOnError' => false]));
        $this->assertSame('WINTER-HTTPCL-0007', ErrorCodes::codeOf($e), $e->getMessage());
    }

    public function testErrorMapperWins(): void {
        $t = (new RecordingTransport())->respond(404, '{}')->respond(500, '{}');
        $mapper = new class implements HttpExchangeErrorMapper {
            public function map(ClientResponse $response, ClientRequest $request): ?Throwable {
                return $response->status === 404 ? new DomainNotFound($request->target->name) : null;
            }
        };
        $c = $this->client($t, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->setErrorMapper($mapper))]);
        $e = $this->thrown(fn() => $c->findRepo('a', 'b'));
        $this->assertTrue($e instanceof DomainNotFound, 'mapper runs before nullOn404: ' . $e::class);
        $this->assertTrue($this->thrown(fn() => $c->getRepo('a', 'b')) instanceof HttpServerErrorException);
    }

    public function testInterceptorOrderAboveCustomizers(): void {
        $t = (new RecordingTransport())->respondJson(200, []);
        $seen = [];
        $first = $this->interceptor(function (ClientRequest $r, ClientExecution $n) use (&$seen) {
            $seen[] = 'i1';
            return $n->execute($r->withHeader('X-Order', 'i1')->withUrl('https://api.test/repos/rewritten'));
        });
        $second = $this->interceptor(function (ClientRequest $r, ClientExecution $n) use (&$seen) {
            $seen[] = 'i2:' . $r->getHeader('X-Order');
            return $n->execute($r->withHeader('X-Order', $r->getHeader('X-Order') . ',i2'));
        });
        $customizer = new class($seen) implements RestRequestCustomizer {
            public function __construct(private array &$seen) {
            }

            public function customize(RestRequestSpec $spec): RestRequestSpec {
                $this->seen[] = 'customizer:' . $spec->getHeader('X-Order');
                return $spec->withHeader('X-Order', $spec->getHeader('X-Order') . ',c');
            }
        };
        $c = $this->client($t, [], [$this->configurer(function ($g, RestTemplate $tpl, HttpClientGroupSpec $s) use ($first, $second, $customizer) {
            $s->addInterceptor($first);
            $s->addInterceptor($second);
            $tpl->addRequestCustomizer($customizer);
        })]);
        $c->plain();
        $this->assertSame(['i1', 'i2:i1', 'customizer:i1,i2'], $seen);
        $this->assertSame('i1,i2,c', $t->lastRequest()->header('X-Order'));
        $this->assertSame('https://api.test/repos/rewritten', $t->lastRequest()->url);

        foreach (['https://evil.test/x', 'https://api.test:8443/x', 'http://api.test/x'] as $target) {
            $t2 = new RecordingTransport();
            $evil = $this->interceptor(fn(ClientRequest $r, ClientExecution $n) => $n->execute($r->withUrl($target)));
            $c2 = $this->client($t2, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->addInterceptor($evil))]);
            $e = $this->thrown(fn() => $c2->plain());
            $this->assertSame('WINTER-HTTPCL-0023', ErrorCodes::codeOf($e), $target);
            $this->assertSame([], $t2->getRequests());
        }
    }

    public function testRetryOn408And429HonoursRetryAfterAnd502503504(): void {
        $date = gmdate('D, d M Y H:i:s', time() + 3) . ' GMT';
        $t = (new RecordingTransport())
            ->respond(429, '', ['retry-after' => '2'])
            ->respond(503, '')
            ->respondJson(200, ['ok' => 1]);
        $c = $this->client($t);
        $this->assertSame(['ok' => 1], $c->retried());
        $this->assertSame(3, count($t->getRequests()));
        $this->assertSame(2000, $this->sleeps[0]);
        $t = (new RecordingTransport())->respond(408)->respond(502)->respondJson(200, []);
        $c = $this->client($t);
        $c->retried();
        $this->assertSame(3, count($t->getRequests()));
        $t = (new RecordingTransport())->respond(429, '', ['Retry-After' => $date])->respond(504)->respondJson(200, []);
        $c = $this->client($t);
        $c->retried();
        $this->assertTrue($this->sleeps[0] >= 1000 && $this->sleeps[0] <= 3000, 'HTTP-date wait ' . $this->sleeps[0]);
        $t = (new RecordingTransport())->respond(429, '', ['Retry-After' => '600'])->respondJson(200, []);
        $c = $this->client($t);
        $c->retried();
        $this->assertSame(5000, $this->sleeps[0], 'capped at maxBackoffMs');
    }

    public function testNoRetryOnOther4xx500AndMappingErrors(): void {
        foreach ([400, 404, 500] as $status) {
            $t = (new RecordingTransport())->respond($status)->respondJson(200, []);
            $c = $this->client($t);
            $this->thrown(fn() => $c->retried());
            $this->assertSame(1, count($t->getRequests()), (string)$status);
        }
        $t = (new RecordingTransport())->respond(200, 'not json')->respondJson(200, []);
        $c = $this->client($t);
        $this->assertSame('WINTER-HTTPCL-0020', ErrorCodes::codeOf($this->thrown(fn() => $c->retried())));
        $this->assertSame(1, count($t->getRequests()));
        // An exception from an interceptor ends the call too.
        $t = (new RecordingTransport())->respondJson(200, []);
        $boom = $this->interceptor(fn() => throw new \RuntimeException('interceptor'));
        $c = $this->client($t, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->addInterceptor($boom))]);
        $this->assertSame('interceptor', $this->thrown(fn() => $c->retried())->getMessage());
        // A transport timeout is retried.
        $t = (new RecordingTransport())->fail(new RestClientTimeoutException('t'))->respondJson(200, ['x' => 1]);
        $this->assertSame(['x' => 1], $this->client($t)->retried());
    }

    public function testStatusRetriesUseFailureClassifierPath(): void {
        $t = (new RecordingTransport())->respond(503, '', ['Retry-After' => '1'])->respond(503)->respond(503);
        $c = $this->client($t);
        $e = $this->thrown(fn() => $c->retried());
        $this->assertTrue($e instanceof HttpServerErrorException, $e::class);
        $this->assertSame(503, $e->getStatusCode());
        $this->assertSame(3, count($t->getRequests()));
        $this->assertSame(1000, $this->sleeps[0]);
    }

    public function testRetryExhaustedSurfacesNormalHttpServerError(): void {
        $t = (new RecordingTransport())->respond(503)->respond(503)->respond(503, 'last');
        $mapper = new class implements HttpExchangeErrorMapper {
            public ?int $mapped = null;

            public function map(ClientResponse $response, ClientRequest $request): ?Throwable {
                $this->mapped = $response->status;
                return null;
            }
        };
        $c = $this->client($t, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->setErrorMapper($mapper))]);
        $e = $this->thrown(fn() => $c->retried());
        $this->assertTrue($e instanceof HttpServerErrorException);
        $this->assertSame('last', $e->getResponseBody());
        $this->assertSame(503, $mapper->mapped, 'the mapper sees the final response');
    }

    public function testStreamingCallsCallbackWithSseDecoderAndCancellation(): void {
        $t = (new RecordingTransport())->respondStream(200, ["data: a\n\n", "data: b\n\n", "data: c\n\n"]);
        $c = $this->client($t);
        $events = [];
        $res = $c->chat(['q' => 1], function (SseEvent $e) use (&$events) {
            $events[] = $e->data;
        });
        $this->assertSame(['a', 'b', 'c'], $events);
        $this->assertTrue($res->isCompleted());
        $this->assertTrue($t->lastRequest()->streamed);
        $this->assertSame('{"q":1}', $t->lastRequest()->body);
        $cancel = new CancellationToken();
        $t = (new RecordingTransport())->respondStream(200, ["data: a\n\n", "data: b\n\n"]);
        $c = $this->client($t);
        $events = [];
        $res = $c->chat([], function (SseEvent $e) use (&$events, $cancel) {
            $events[] = $e->data;
            $cancel->cancel();
        }, $cancel);
        $this->assertSame(['a'], $events);
        $this->assertTrue($res->isCancelled());
        // A non-stream call with a cancelled token is never sent.
        $this->assertSame(0, $t->remaining());
    }

    public function testStreamNotRetriedAfterFirstItem(): void {
        $t = (new RecordingTransport())->respondStream(503, ['busy'])->respondStream(200, ['one', 'two']);
        $c = $this->client($t);
        $got = [];
        $res = $c->chatRetried(function (string $chunk) use (&$got) {
            $got[] = $chunk;
        });
        $this->assertSame(['one', 'two'], $got, 'retried before the first item');
        $this->assertSame(2, count($t->getRequests()));
        $t = (new RecordingTransport())->respondStream(200, ['one', 'two'])->respondStream(200, ['again']);
        $c = $this->client($t);
        $e = $this->thrown(fn() => $c->chatRetried(function (string $chunk) {
            throw new RestClientException('consumer failed after ' . $chunk);
        }));
        $this->assertSame('consumer failed after one', $e->getMessage());
        $this->assertSame(1, count($t->getRequests()), 'never retried after an item was delivered');
    }

    public function testSecondExecuteAfterStreamItemThrows(): void {
        $t = (new RecordingTransport())->respondStream(200, ["data: x\n\n"])->respondStream(200, ["data: y\n\n"]);
        $twice = $this->interceptor(function (ClientRequest $r, ClientExecution $n) {
            $n->execute($r);
            return $n->execute($r);
        });
        $c = $this->client($t, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->addInterceptor($twice))]);
        $e = $this->thrown(fn() => $c->chat([], fn() => null));
        $this->assertSame('WINTER-HTTPCL-0022', ErrorCodes::codeOf($e), $e->getMessage());
        $this->assertSame(1, count($t->getRequests()));
    }

    public function testStream4xxBeforeFirstItemGivesCappedErrorAndMetricsAtStreamEnd(): void {
        $t = (new RecordingTransport())->respondStream(429, [str_repeat('e', RestTemplate::STREAM_ERROR_BODY_MAX), 'tail']);
        $c = $this->client($t);
        $called = false;
        $e = $this->thrown(fn() => $c->chat([], function () use (&$called) {
            $called = true;
        }));
        $this->assertTrue($e instanceof HttpClientErrorException, $e::class);
        $this->assertSame(429, $e->getStatusCode());
        $this->assertSame(RestTemplate::STREAM_ERROR_BODY_MAX, strlen($e->getResponseBody()));
        $this->assertFalse($called);
        // The chain's execute() returns only when the stream ended.
        $order = [];
        $t = (new RecordingTransport())->respondStream(200, ["data: a\n\n"]);
        $probe = $this->interceptor(function (ClientRequest $r, ClientExecution $n) use (&$order) {
            $res = $n->execute($r);
            $order[] = 'execute returned, completed=' . var_export($res->stream?->isCompleted(), true);
            return $res;
        });
        $c = $this->client($t, [], [$this->configurer(fn($g, $tpl, HttpClientGroupSpec $s) => $s->addInterceptor($probe))]);
        $c->chat([], function () use (&$order) {
            $order[] = 'item';
        });
        $this->assertSame(['item', 'execute returned, completed=true'], $order);
    }

    public function testPropagationOnlyAllowlistedHeadersAndNothingOutsideRequest(): void {
        $incoming = new class extends HttpRequest {
            public function __construct() {
            }

            public function getHeader(string $headerName): ?array {
                return match (strtolower($headerName)) {
                    'x-request-id' => ['rid-1'],
                    'authorization' => ['Bearer caller'],
                    default => null,
                };
            }

            public function getCookieHeader(): string {
                return 'sid=1';
            }
        };
        $t = (new RecordingTransport())->respondJson(200, [])->respondJson(200, []);
        $current = $incoming;
        $c = $this->client($t, ['propagate.headers' => ['X-Request-Id', 'X-Missing']], [], function () use (&$current) {
            return $current;
        });
        $c->plain();
        $r = $t->lastRequest();
        $this->assertSame('rid-1', $r->header('X-Request-Id'));
        $this->assertNull($r->header('Authorization'));
        $this->assertNull($r->header('Cookie'));
        $this->assertNull($r->header('X-Missing'));
        $current = null;
        $c->plain();
        $this->assertNull($t->lastRequest()->header('X-Request-Id'));
        $e = $this->thrown(fn() => $this->client(new RecordingTransport(), ['propagate.headers' => ['Authorization']]));
        $this->assertSame('WINTER-HTTPCL-0012', ErrorCodes::codeOf($e));
    }

    public function testCookiePropagationToUntrustedHostRefusedAtBoot(): void {
        $e = $this->thrown(fn() => $this->client(new RecordingTransport(), ['propagate.cookies' => true]));
        $this->assertSame('WINTER-HTTPCL-0010', ErrorCodes::codeOf($e), $e->getMessage());
        $this->client(new RecordingTransport(), ['propagate.cookies' => true, 'propagate.trustedHosts' => ['*.test', 'api.test']]);
    }

    public function testAbsoluteClassUrlOutsideTrustRefusesGroupAuth(): void {
        $group = ['baseUrl' => 'https://api.test', 'auth.type' => 'bearer', 'auth.token' => 'TOKEN-SECRET'];
        $e = $this->thrown(fn() => HttpExchangeTestFactory::create(OtherHostClient::class, new RecordingTransport(), '', $group));
        $this->assertSame('WINTER-HTTPCL-0010', ErrorCodes::codeOf($e));
        $this->assertTrue(str_contains($e->getMessage(), 'other.example.com') && str_contains($e->getMessage(), 'github'), $e->getMessage());
        $this->assertFalse(str_contains($e->getMessage(), 'TOKEN-SECRET'));
        $t = (new RecordingTransport())->respondJson(200, []);
        $c = HttpExchangeTestFactory::create(OtherHostClient::class, $t, '', $group + ['propagate.trustedHosts' => ['other.example.com']]);
        $c->get();
        $this->assertSame('Bearer TOKEN-SECRET', $t->lastRequest()->header('Authorization'));
        $this->assertSame('https://other.example.com/x/y', $t->lastRequest()->url);
    }

    public function testStaticAuthKinds(): void {
        $t = (new RecordingTransport())->respondJson(200, [])->respondJson(200, [])->respondJson(200, []);
        $this->client($t, ['auth.type' => 'basic', 'auth.username' => 'u', 'auth.password' => 'p'])->plain();
        $this->assertSame('Basic ' . base64_encode('u:p'), $t->lastRequest()->header('Authorization'));
        $this->client($t, ['auth.type' => 'header', 'auth.name' => 'X-Api-Key', 'auth.value' => 'k'])->plain();
        $this->assertSame('k', $t->lastRequest()->header('X-Api-Key'));
        $this->client($t, ['auth.type' => 'bearer', 'auth.token' => 't'])->plain();
        $this->assertSame('Bearer t', $t->lastRequest()->header('Authorization'));
        foreach ([['auth.type' => 'bearer'], ['auth.type' => 'oauth'], ['auth.type' => 'relay'],
                     ['unknownKey' => 1]] as $bad) {
            $e = $this->thrown(fn() => $this->client(new RecordingTransport(), $bad));
            $this->assertSame('WINTER-HTTPCL-0012', ErrorCodes::codeOf($e), json_encode($bad) . ': ' . $e->getMessage());
        }
    }

    // 2.4+ (doc 10): a group's apiVersion block is a version inserter on the group's own template.
    public function testApiVersionInserterAddsHeader(): void {
        $t = (new RecordingTransport())->respondJson(200, [])->respondJson(200, []);
        $this->client($t, ['apiVersion.insert' => 'header', 'apiVersion.default' => '2.1'])->plain();
        $this->assertSame('2.1', $t->lastRequest()->header('API-Version'));
        $this->client($t, ['apiVersion.insert' => 'query', 'apiVersion.name' => 'v', 'apiVersion.default' => '3'])->plain();
        $this->assertTrue(str_ends_with($t->lastRequest()->url, 'v=3'), $t->lastRequest()->url);
        foreach ([['apiVersion.insert' => 'mediaType'], ['apiVersion.insert' => 'header', 'apiVersion.default' => 'x'],
                     ['apiVersion.default' => '1']] as $bad) {
            $e = $this->thrown(fn() => $this->client(new RecordingTransport(), $bad));
            $this->assertSame('WINTER-APIVER-0005', ErrorCodes::codeOf($e), json_encode($bad) . ': ' . $e->getMessage());
        }
        $e = $this->thrown(fn() => $this->client(new RecordingTransport(), ['apiVersion.insert' => 'header', 'apiVersion.other' => 1]));
        $this->assertSame('WINTER-HTTPCL-0012', ErrorCodes::codeOf($e), 'an unknown group key');
    }

    public function testCustomTransportWithCredentialsNeedsTransportTrusted(): void {
        $e = $this->thrown(fn() => $this->client(new RecordingTransport(),
            ['auth.type' => 'bearer', 'auth.token' => 't', 'transportTrusted' => false]));
        $this->assertSame('WINTER-HTTPCL-0010', ErrorCodes::codeOf($e));
        $this->assertTrue(str_contains($e->getMessage(), 'transportTrusted'), $e->getMessage());
        $this->client(new RecordingTransport(), ['transportTrusted' => false]);
    }

    public function testCrLfInHeaderParamRejected(): void {
        $t = new RecordingTransport();
        $c = $this->client($t);
        $e = $this->thrown(fn() => $c->createIssue('o', 'r', new NewIssue('t'), "x\r\nInjected: 1"));
        $this->assertTrue($e instanceof RestClientException, $e::class);
        $this->assertTrue(str_contains($e->getMessage(), 'CR/LF'));
        $this->assertSame([], $t->getRequests());
    }


    public function testQueryValuesNeverInErrorsOrMetricLabels(): void {
        $t = (new RecordingTransport())->respond(500, 'x');
        $e = $this->thrown(fn() => $this->client($t)->list('owner-SECRET-P', sort: 'SECRET-Q'));
        $this->assertTrue($e instanceof HttpServerErrorException, $e::class);
        $this->assertTrue(str_contains($t->lastRequest()->url, 'SECRET-Q'));
        $this->assertFalse(str_contains($e->getMessage(), 'SECRET-Q'), $e->getMessage());

        $seen = [];
        $registry = new class($seen) extends PrometheusMetricRegistry {
            public function __construct(private array &$seen) {
            }

            public function observe(string $name, float $value, array $labels = []): void {
                $this->seen[] = [$name, $labels];
            }

            public function incr(string $name, array $labels = []): void {
                $this->seen[] = [$name, $labels];
            }
        };
        $m = ExchangeMethodFactory::forInterface(GitHubClient::class)->methods['list'];
        $metrics = new ClientMetricsInterceptor('github', fn() => $registry);
        $request = new ClientRequest('GET', 'https://api.test/repos/owner-SECRET-P?sort=SECRET-Q', [], null, $m);
        $next = new class implements ClientExecution {
            public function execute(ClientRequest $request): ClientResponse {
                return new ClientResponse(503, [], '');
            }
        };
        $metrics->intercept($request, $next);
        $this->assertSame(ClientMetricsInterceptor::DURATION, $seen[0][0]);
        $this->assertSame(['client' => 'github', 'method' => 'GET', 'uri' => $m->template, 'status' => '503'], $seen[0][1]);
        $this->assertSame([ClientMetricsInterceptor::ERRORS, ['client' => 'github', 'uri' => $m->template, 'kind' => 'status']], $seen[1]);
        $this->assertFalse(str_contains(json_encode($seen), 'SECRET'), json_encode($seen));
    }

    public function testRecordingTransportUnexpectedCallIsLogicException(): void {
        $t = new RecordingTransport();
        $e = $this->thrown(fn() => $this->client($t)->getRepo('a', 'b'));
        $this->assertTrue($e instanceof \LogicException, $e::class);
        $this->assertSame('WINTER-HTTPCL-0030', ErrorCodes::codeOf($e));
        $this->assertTrue(str_contains($e->getMessage(), 'GET https://api.test/repos/a/b'), $e->getMessage());
    }
}
