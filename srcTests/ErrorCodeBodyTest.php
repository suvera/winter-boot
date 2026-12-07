<?php
declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';

use dev\winterframework\core\web\error\ErrorBodyConfig;
use dev\winterframework\core\web\error\ErrorCodeBody;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\exception\code\ErrorCodeSettings;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\mcp\McpServer;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\telemetry\web\OpenTelemetryWebInterceptor;
use dev\winterframework\util\log\LoggerManager;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use RuntimeException;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** Error codes in response bodies, MCP errors and log lines (doc 15 slice B, 2.4+). */
final class ErrorCodeBodyTest extends TestCase {

    private const CORS = ['winter.web.cors.allowedOrigins' => 'https://a.io'];

    private function legacy(array $props = []): DispatcherHarness {
        return new DispatcherHarness([PController::class, PApiController::class], $props);
    }

    private function problems(array $props = [], ?ErrorBodyConfig $cfg = null): DispatcherHarness {
        return new DispatcherHarness([PController::class, PApiController::class], $props, [],
            new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true), $cfg));
    }

    /** @return array{0: mixed, 1: array} result, log records */
    private function captureLogs(callable $fn): array {
        $handler = new TestHandler(Level::Debug);
        $logger = LoggerManager::getLogger();
        $logger->pushHandler($handler);
        try {
            $out = $fn();
        } finally {
            $logger->popHandler();
        }
        return [$out, $handler->getRecords()];
    }

    private static function messages(array $records): string {
        return implode("\n", array_map(fn($r) => (string)$r['message'], $records));
    }

    public function testLegacyBodiesCarryCodesByDefault(): void {
        (new \ReflectionProperty(ErrorCodeBody::class, 'warned'))->setValue(null, []);
        $h = $this->legacy();
        [$s, $body] = $h->call('GET', '/pd/nowhere/x');
        $this->assertSame(404, $s);
        $this->assertSame('WINTER-WEB-0001', $body['code']);
        $this->assertFalse(isset($body['incidentId']), 'no incident id on a 4xx');

        [, $body] = $h->call('GET', '/pd/q');
        $this->assertSame('WINTER-WEB-0010', $body['code'], 'a missing parameter');

        // An application's 503 HttpRestException: message echoed as before, uncoded, with an incident id.
        [[$s, $body], $records] = $this->captureLogs(fn() => $h->call('GET', '/pd/rest5'));
        $this->assertSame(503, $s);
        $this->assertSame('db host 10.0.0.7 down', $body['error']);
        $this->assertSame('WINTER-APP-0000', $body['code']);
        $this->assertTrue(preg_match('/^[0-9a-f]{16}$/', $body['incidentId']) === 1);
        $this->assertTrue(str_contains(self::messages($records), 'has no specific error code'), 'uncoded app class warned');

        // An unexpected throwable: no detail, WEB-0500, and the id in the ERROR log.
        [[$s, $body], $records] = $this->captureLogs(fn() => $h->call('GET', '/pd/boom'));
        $this->assertSame(500, $s);
        $this->assertNull($body['error']);
        $this->assertSame('WINTER-WEB-0500', $body['code']);
        $this->assertTrue(str_contains(self::messages($records), 'incident=' . $body['incidentId']), 'id is logged');
    }

    public function testDeliberate5xxKeepsItsCodeWithoutIncident(): void {
        $c = ErrorCodeBody::resolve(503, new ConcurrencyLimitExceededException('orders', 2));
        $this->assertSame('WINTER-RETRY-0002', $c->code);
        $this->assertNull($c->incidentId);
        $this->assertTrue($c->clientVisible);

        // A framework 5xx with a framework code that is not client-visible collapses.
        $t = new HttpRestException(HttpStatus::$SERVICE_UNAVAILABLE, 'pool down')->withWinterErrorCode(RateError::RATE_STORE_UNAVAILABLE);
        $this->assertSame('WINTER-RATE-0002', ErrorCodeBody::resolve(503, $t)->code, 'RATE_STORE_UNAVAILABLE is client-visible');
        $t = new HttpRestException(HttpStatus::$INTERNAL_SERVER_ERROR, 'x')->withWinterErrorCode(WebError::RESPONSE_ENCODING);
        $c = ErrorCodeBody::resolve(500, $t);
        $this->assertSame('WINTER-WEB-0500', $c->code);
        $this->assertSame('WINTER-WEB-0502', $c->internalCode);
        $this->assertTrue($c->incidentId !== null);

        // No throwable: a framework response, never APP-0000.
        $this->assertSame('WINTER-WEB-0000', ErrorCodeBody::resolve(403, null)->code);
    }

    public function testUncodedWarningOncePerClassAndCapped(): void {
        $warned = new \ReflectionProperty(ErrorCodeBody::class, 'warned');
        $saved = $warned->getValue();
        try {
            $warned->setValue(null, []);
            [, $records] = $this->captureLogs(function () {
                ErrorCodeBody::resolve(409, new RuntimeException('a'));
                ErrorCodeBody::resolve(409, new RuntimeException('b'));
            });
            $this->assertSame(1, substr_count(self::messages($records), 'RuntimeException has no specific error code'));
            $full = [];
            for ($i = 0; $i < 256; $i++) {
                $full['C' . $i] = true;
            }
            $warned->setValue(null, $full);
            ErrorCodeBody::resolve(409, new \LogicException('c'));
            $this->assertSame(256, count($warned->getValue()), 'the warned-class map stays capped');
        } finally {
            $warned->setValue(null, $saved);
        }
    }

    public function testIncidentIdIsTheTraceIdWhenASpanIsPresent(): void {
        $req = new InternalHttpRequest(new McpStubRequest(), 'GET', '/x', [], [], '', '', new HttpHeaders());
        $trace = str_repeat('ab', 16);
        $req->setAttribute(OpenTelemetryWebInterceptor::SPAN_ATTRIBUTE, new class($trace) {
            public function __construct(private string $id) {
            }

            public function getContext(): object {
                return new class($this->id) {
                    public function __construct(private string $id) {
                    }

                    public function getTraceId(): string {
                        return $this->id;
                    }
                };
            }
        });
        $this->assertSame($trace, ErrorCodeBody::incidentId($req));
        $this->assertTrue(preg_match('/^[0-9a-f]{16}$/', ErrorCodeBody::incidentId(null)) === 1);
    }

    public function testProblemModeCodesAndOptOut(): void {
        [, $body] = $this->problems()->call('GET', '/pd/boom');
        $this->assertSame('WINTER-WEB-0500', $body['code']);
        $this->assertTrue(isset($body['incidentId']));
        [, $body] = $this->problems([], new ErrorBodyConfig(false))->call('GET', '/pd/boom');
        $this->assertFalse(isset($body['code']) || isset($body['incidentId']), 'includeCode false: no code');
    }

    public function testRendererEncodingFailureBothModes(): void {
        foreach ([true, false] as $includeCode) {
            $res = new ResponseEntity();
            $res->setOutputStream(new BufferedHttpOutputStream());
            $res->setBody(['name' => "bad \xB1 utf8"]);
            $req = new InternalHttpRequest(new McpStubRequest(), 'GET', '/x', [], [], '', '', new HttpHeaders());
            [, $records] = $this->captureLogs(fn() => new DefaultResponseRenderer(false, $includeCode)->render($res, $req));
            $raw = $res->getOutputStream()->getContents();
            $this->assertSame(500, $res->getStatus()->getValue());
            if ($includeCode) {
                $body = json_decode($raw, true);
                $this->assertSame('WINTER-WEB-0500', $body['code']);
                $this->assertNull($body['error']);
                $this->assertFalse(str_contains($raw, 'Malformed'), 'the encoder message stays in the log');
                $this->assertTrue(str_contains(self::messages($records), '[WINTER-WEB-0502] incident=' . $body['incidentId']));
            } else {
                $this->assertTrue(str_starts_with($raw, 'JSON Encoding error: '), 'pre-2.4 text with the opt-out');
            }
        }
    }

    public function testRefusedPreflightCarriesCodeInEitherFormat(): void {
        $headers = ['Origin' => 'https://evil.io', 'Access-Control-Request-Method' => 'GET'];
        [$s, $body] = $this->legacy(self::CORS)->call('OPTIONS', '/pd/q', [], null, $headers);
        $this->assertSame(403, $s);
        $this->assertSame('WINTER-WEB-0403', $body['code']);
        $this->assertSame('CORS request not allowed', $body['error']);

        [$s, $body, $res] = $this->problems(self::CORS)->call('OPTIONS', '/pd/q', [], null, $headers);
        $this->assertSame(403, $s);
        $this->assertSame('application/problem+json', $res->getHeaders()->getContentType());
        $this->assertSame('WINTER-WEB-0403', $body['code']);
        $this->assertTrue(str_contains((string)$res->getHeaders()->getFirst('Vary'), 'Origin'), 'CORS Vary kept');

        ErrorCodeSettings::configure(false, true);
        try {
            [$s, , , $raw] = $this->legacy(self::CORS)->call('OPTIONS', '/pd/q', [], null, $headers);
            $this->assertSame(403, $s);
            $this->assertSame('', $raw, 'includeCode false: no body, as before 2.4');
        } finally {
            ErrorCodeSettings::configure(true, true);
        }
    }

    /** A developer-built 5xx problem stays as authored: no detail added, no incident id. */
    public function testAuthored5xxProblemUntouched(): void {
        $h = $this->problems();
        $ctl = new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true));
        $res = new ResponseEntity();
        $res->setOutputStream(new BufferedHttpOutputStream());
        $req = new InternalHttpRequest(new McpStubRequest(), 'GET', '/x', [], [], '', '', new HttpHeaders());
        $ex = new \dev\winterframework\web\problem\ErrorResponseException(
            new \dev\winterframework\web\problem\ProblemDetail(503, title: 'Down for maintenance'));
        $ctl->handleError($req, $res, HttpStatus::$SERVICE_UNAVAILABLE, $ex);
        $body = json_decode($res->getOutputStream()->getContents(), true);
        $this->assertSame(503, $body['status']);
        $this->assertFalse(isset($body['detail']), 'no detail added: ' . json_encode($body));
        $this->assertFalse(isset($body['incidentId']));
        $this->assertSame('WINTER-APP-0000', $body['code']);
        unset($h);
    }

    /** A subclass with its own constructor that never calls the parent still renders. */
    public function testLegacySubclassWithoutParentConstructor(): void {
        $ctl = new class extends \dev\winterframework\core\web\error\DefaultErrorController {
            public function __construct() {
            }
        };
        (new \ReflectionProperty(\dev\winterframework\core\web\error\DefaultErrorController::class, 'renderer'))
            ->setValue($ctl, new DefaultResponseRenderer());
        $res = new ResponseEntity();
        $res->setOutputStream(new BufferedHttpOutputStream());
        $req = new InternalHttpRequest(new McpStubRequest(), 'GET', '/x', [], [], '', '', new HttpHeaders());
        $ctl->handleError($req, $res, HttpStatus::$NOT_FOUND, null);
        $body = json_decode($res->getOutputStream()->getContents(), true);
        $this->assertSame(404, $body['status']);
        $this->assertSame('WINTER-WEB-0001', $body['code'], 'falls back to the process-wide switch');
    }

    public function testUnauthorizedBodyFollowsTheSwitch(): void {
        $this->assertSame('WINTER-WEB-0401', ResponseEntity::getUnauthorizedBody()['code']);
        ErrorCodeSettings::configure(false, true);
        try {
            $this->assertSame(['timestamp', 'status', 'message', 'error'], array_keys(ResponseEntity::getUnauthorizedBody()));
        } finally {
            ErrorCodeSettings::configure(true, true);
        }
    }

    public function testMcpErrorsCarryWinterCode(): void {
        $this->assertSame(['code' => McpServer::METHOD_NOT_FOUND, 'message' => 'm', 'data' => ['winterCode' => 'WINTER-MCP-0012']],
            McpServer::error(1, McpServer::METHOD_NOT_FOUND, 'm')['error']);
        $this->assertSame('WINTER-MCP-0500', McpServer::error(1, McpServer::INTERNAL_ERROR, 'internal error')['error']['data']['winterCode']);
        $this->assertSame(['winterCode' => 'WINTER-MCP-0005'], McpServer::toolErrorResult('not permitted', 'WINTER-MCP-0005')['_meta']);
        ErrorCodeSettings::configure(false, true);
        try {
            $this->assertFalse(isset(McpServer::error(1, McpServer::INTERNAL_ERROR, 'x')['error']['data']));
            $this->assertFalse(isset(McpServer::toolErrorResult('x', 'WINTER-MCP-0005')['_meta']));
        } finally {
            ErrorCodeSettings::configure(true, true);
        }
    }

    public function testExceptionLogLinesStartWithTheCode(): void {
        $logger = new class {
            use Wlf4p;
        };
        $e = new HttpRestException(HttpStatus::$BAD_REQUEST, 'x')->withWinterErrorCode(WebError::PARAM_MISSING);
        [, $records] = $this->captureLogs(fn() => $logger::logException($e, 'failed. '));
        // The logger puts the calling class first; the code starts the message proper.
        $this->assertTrue(str_contains((string)$records[0]['message'], ' [WINTER-WEB-0010] failed. x on File'));
        [, $records] = $this->captureLogs(fn() => $logger::logEx(new RuntimeException('y'), 'oops '));
        $this->assertTrue(str_contains((string)$records[0]['message'], ' [WINTER-CORE-0001] oops RuntimeException'));

        ErrorCodeSettings::configure(true, false);
        try {
            [, $records] = $this->captureLogs(fn() => $logger::logException($e, 'failed. '));
            $msg = (string)$records[0]['message'];
            $this->assertTrue(str_contains($msg, ' failed. x on File') && !str_contains($msg, '[WINTER-'), 'opt-out: pre-2.4 line');
        } finally {
            ErrorCodeSettings::configure(true, true);
        }
    }
}
