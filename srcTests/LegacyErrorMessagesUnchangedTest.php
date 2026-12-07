<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';

use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\websocket\WebSocketConfig;
use dev\winterframework\core\web\websocket\WebSocketEndpoint;
use dev\winterframework\core\web\websocket\WebSocketHandlerRegistry;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/**
 * BC golden (doc 15 §12): attaching error codes never changes an exception
 * message, its class family or the HTTP status. Messages captured from
 * 5a34204, before any exception class carried a code.
 */
final class LegacyErrorMessagesUnchangedTest extends TestCase {

    /** @return array{0: int, 1: ?Throwable} status and the throwable the error controller saw */
    private function fail(string $method, string $uri, array $q = [], ?string $body = null, ?string $ct = null): array {
        $spy = new class implements ErrorController {
            public ?Throwable $seen = null;
            public function handleError(HttpRequest $request, ResponseEntity $response, HttpStatus $status, ?Throwable $t = null): void {
                $this->seen = $t;
                $response->withStatus($status);
            }
        };
        $h = new DispatcherHarness([PController::class, PApiController::class], [], [], $spy);
        [$status] = $h->call($method, $uri, $q, null, [], $body, $ct);
        return [$status, $spy->seen];
    }

    public function testNotFoundMessageByteIdentical(): void {
        [$s, $t] = $this->fail('GET', '/pd/nowhere/x');
        $this->assertSame(404, $s);
        $this->assertSame('Could not find Requested URI [GET]pd/nowhere/x', $t?->getMessage());
        $this->assertSame(404, $t->getCode());
    }

    public function testConsumesMessageByteIdentical(): void {
        [$s, $t] = $this->fail('POST', '/pd/xml', [], '{}', 'application/json');
        $this->assertSame(400, $s);
        $this->assertSame('Bad Request: expected request types [application/xml, but got "application/json"', $t?->getMessage());
    }

    public function testMissingParameterMessageByteIdentical(): void {
        [$s, $t] = $this->fail('GET', '/pd/missing');
        $this->assertSame(400, $s);
        $this->assertSame('Bad Request: Missing parameter nobody', $t?->getMessage());
    }

    public function testParamRequiredAndInvalidMessagesByteIdentical(): void {
        [, $t] = $this->fail('GET', '/pd/q');
        $this->assertSame('Bad Request: parameter "n" is required.', $t?->getMessage());
        [, $t] = $this->fail('GET', '/pd/q', ['n' => 'abc']);
        $this->assertSame('Bad Request: Invalid value for parameter "n".', $t?->getMessage());
        [, $t] = $this->fail('POST', '/pd/body', [], '{bad', 'application/json');
        $this->assertSame('Bad Request: Invalid JSON, Invalid JSON string', $t?->getMessage());
        [, $t] = $this->fail('GET', '/pd/items/99999999999999999999');
        $this->assertSame('Bad Request: Invalid value for path variable "id"', $t?->getMessage());
        [, $t] = $this->fail('GET', '/pd/rest4');
        $this->assertSame("Order App\\Foo\\Bar\x07 exists", $t?->getMessage());
        $this->assertSame(409, $t->getCode());
    }

    public function testWebSocketRefusalMessagesByteIdentical(): void {
        $ref = new \ReflectionClass(WebSocketEndpoint::class);
        $ep = $ref->newInstanceWithoutConstructor();
        $reg = new WebSocketHandlerRegistry();
        $reg->register('/ws/chat', 'X');
        $ref->getProperty('handlers')->setValue($ep, $reg);
        $cfg = (new \ReflectionClass(WebSocketConfig::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(WebSocketConfig::class, 'allowedOrigins'))->setValue($cfg, []);
        $ref->getProperty('config')->setValue($ep, $cfg);

        $req = function (string $method, array $headers): HttpRequest {
            $r = (new \ReflectionClass(HttpRequest::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(HttpRequest::class, 'method'))->setValue($r, $method);
            $h = new \dev\winterframework\web\http\HttpHeaders();
            foreach ($headers as $k => $v) {
                $h->add($k, $v);
            }
            (new \ReflectionProperty(HttpRequest::class, 'headers'))->setValue($r, $h);
            return $r;
        };
        $key = base64_encode(str_repeat('k', 16));
        $cases = [
            ['/ws/none', 'GET', [], 404, 'No WebSocket endpoint at this path'],
            ['/ws/chat', 'GET', [], 400, 'Invalid WebSocket handshake'],
            ['/ws/chat', 'GET', ['Sec-WebSocket-Key' => $key, 'Sec-WebSocket-Version' => '8'], 426, 'Unsupported WebSocket version'],
            ['/ws/chat', 'GET', ['Sec-WebSocket-Key' => $key, 'Sec-WebSocket-Version' => '13',
                'Origin' => 'https://evil.io', 'Host' => 'app.example.com'], 403, 'Origin not allowed'],
        ];
        foreach ($cases as [$uri, $m, $hdr, $status, $msg]) {
            $e = $ep->precheck($uri, $req($m, $hdr));
            $this->assertSame($msg, $e?->getMessage(), $msg);
            $this->assertSame($status, $e->getStatus()->getValue(), $msg);
        }
    }

    public function testLegacyErrorBodyByteIdenticalWithDefaults(): void {
        // The full set of legacy bodies is pinned by ErrorFormatDefaultUnchangedTest;
        // here one body per family proves error codes do not leak into them.
        $h = new DispatcherHarness([PController::class, PApiController::class], ['winter.web.error.includeCode' => false]);
        [, , , $raw] = $h->call('GET', '/pd/q');
        $raw = (string)preg_replace('/"timestamp":"[^"]+"/', '"timestamp":"T"', $raw);
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: parameter \\"n\\" is required."}', $raw);
        [, , , $raw] = $h->call('GET', '/pd/boom');
        $raw = (string)preg_replace('/"timestamp":"[^"]+"/', '"timestamp":"T"', $raw);
        $this->assertSame('{"timestamp":"T","status":500,"message":"Internal Server Error","error":null}', $raw);
    }
}
