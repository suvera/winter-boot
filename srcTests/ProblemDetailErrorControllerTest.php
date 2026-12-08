<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';
require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\web\error\BadRequestBindingException;
use dev\winterframework\core\web\error\BindingErrorKind;
use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\MethodNotAllowedException;
use dev\winterframework\core\web\error\NotFoundProblemException;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\error\UnsupportedMediaTypeException;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\validation\ConstraintViolation;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use dev\winterframework\util\log\LoggerManager;
use winterBootTests\Fixtures\Problem\PSpyCustomizer;
use winterBootTests\Support\TestCase;

final class ProblemDetailErrorControllerTest extends TestCase {

    private const BASE = 'https://api.example.com/problems/';

    private function controller(string $base = '', ?PSpyCustomizer $c = null, bool $timestamp = false): ProblemDetailErrorController {
        HttpStatus::init();
        $ctl = new ProblemDetailErrorController(
            new DefaultResponseRenderer(),
            new ProblemDetailsConfig(true, $base, true, $timestamp)
        );
        if ($c !== null) {
            $ctl->setCustomizer($c);
        }
        return $ctl;
    }

    /** @return array{0: int, 1: array, 2: ResponseEntity, 3: string} */
    private function render(
        ProblemDetailErrorController $ctl,
        ?\Throwable $t,
        ?HttpStatus $status = null,
        string $uri = '/api/users/abc',
        ?ResponseEntity $res = null
    ): array {
        HttpStatus::init();
        $req = new InternalHttpRequest(new McpStubRequest(), 'GET', $uri, [], [], '', '', new HttpHeaders());
        $res ??= new ResponseEntity();
        $res->setOutputStream(new BufferedHttpOutputStream());
        $ctl->handleError($req, $res, $status ?? HttpStatus::$INTERNAL_SERVER_ERROR, $t);
        $raw = $res->getOutputStream()->getContents();
        return [$res->getStatus()->getValue(), (array)json_decode($raw, true), $res, $raw];
    }

    public function testNotFoundProblemWithTypeBase(): void {
        [$status, $body] = $this->render($this->controller(self::BASE),
            new NotFoundProblemException('GET', '/api/users/abc', 'legacy'), HttpStatus::$NOT_FOUND);
        $this->assertSame(404, $status);
        $this->assertSame([
            'type' => self::BASE . 'not-found',
            'title' => 'Resource not found',
            'status' => 404,
            'detail' => 'No endpoint for GET /api/users/abc',
            'instance' => '/api/users/abc',
            'code' => 'WINTER-WEB-0001',
        ], $body);
    }

    public function testAboutBlankWithoutTypeBase(): void {
        [, $body] = $this->render($this->controller(),
            new NotFoundProblemException('GET', '/x', 'legacy'), HttpStatus::$NOT_FOUND);
        $this->assertSame('about:blank', $body['type']);
        $this->assertSame('Not Found', $body['title'], 'about:blank: title = reason phrase');
    }

    public function testHttpRest5xxMessageNeverInDetail(): void {
        [$status, $body, , $raw] = $this->render($this->controller(),
            new HttpRestException(HttpStatus::$SERVICE_UNAVAILABLE, 'db host 10.0.0.7 down'));
        $this->assertSame(503, $status);
        $this->assertFalse(array_key_exists('detail', $body));
        $this->assertFalse(str_contains($raw, '10.0.0.7'));
        $this->assertSame('Service Unavailable', $body['title']);
    }

    public function testGenericThrowable500HasNoDetail(): void {
        [$status, $body, , $raw] = $this->render($this->controller(), new \RuntimeException('secret internal state'));
        $this->assertSame(500, $status);
        $this->assertTrue(preg_match('/^[0-9a-f]{16}$/', $body['incidentId'] ?? '') === 1, 'an incident id on an unexpected 5xx');
        unset($body['incidentId']);
        $this->assertSame(['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500,
            'instance' => '/api/users/abc', 'code' => 'WINTER-WEB-0500'], $body);
        $this->assertFalse(str_contains($raw, 'secret'));
        $this->assertFalse(str_contains($raw, 'RuntimeException'));
    }

    public function testErrorResponseDetailKeptFor5xx(): void {
        $e = new ErrorResponseException(ProblemDetail::forStatusAndDetail(503, 'Maintenance until 10:00 UTC'));
        [$status, $body] = $this->render($this->controller(self::BASE), $e);
        $this->assertSame(503, $status);
        $this->assertSame('Maintenance until 10:00 UTC', $body['detail']);
        $this->assertSame('about:blank', $body['type'], 'the app problem keeps its own type');
        $this->assertSame(null, $e->getBody()->getInstance(), "the exception's problem is not mutated");
    }

    public function testInstanceStripsQueryAndControlChars(): void {
        $this->assertSame('/a/bc', ProblemDetailErrorController::instanceOf("/a/b\x01c?token=secret"));
        $this->assertSame('/a', ProblemDetailErrorController::instanceOf('a?x=1'));
        [, $body, , $raw] = $this->render($this->controller(), null, HttpStatus::$BAD_REQUEST, "/q/x\r\ny?token=secret");
        $this->assertSame('/q/xy', $body['instance']);
        $this->assertFalse(str_contains($raw, 'secret'));
        $long = ProblemDetailErrorController::instanceOf('/' . str_repeat('a', 2000));
        $this->assertTrue(strlen($long) <= 513, 'capped by sanitizeUriForError');
    }

    public function testInstancePercentEncodes(): void {
        $this->assertSame('/a%20b/%3Cx%3E/%22q%22', ProblemDetailErrorController::instanceOf('/a b/<x>/"q"'));
        $this->assertSame('/caf%C3%A9', ProblemDetailErrorController::instanceOf("/caf\xC3\xA9"));
        $this->assertSame("/ok-._~!$&'()*+,;=:@/x", ProblemDetailErrorController::instanceOf("/ok-._~!$&'()*+,;=:@/x"));
    }

    public function testInstanceKeepsValidPercentEscapes(): void {
        $this->assertSame('/a%20b', ProblemDetailErrorController::instanceOf('/a%20b'));
        $this->assertSame('/a%25zz', ProblemDetailErrorController::instanceOf('/a%zz'));
        $this->assertSame('/a%25', ProblemDetailErrorController::instanceOf('/a%'));
        $this->assertSame('/%41%2f', ProblemDetailErrorController::instanceOf('/%41%2f'));
    }

    public function testBindingDetailBuiltFromKind(): void {
        $expect = [
            [BindingErrorKind::ParamMissing, 'limit', 'Required parameter "limit" is missing', ['parameter' => 'limit']],
            [BindingErrorKind::ParamInvalid, 'limit', 'Parameter "limit" has an invalid value', ['parameter' => 'limit']],
            [BindingErrorKind::BodyInvalidJson, null, 'The request body is not valid JSON', []],
            [BindingErrorKind::BodyBinding, null, 'The request body does not match the expected structure', []],
            [BindingErrorKind::MissingParameter, 'id', 'Required parameter "id" is missing', ['parameter' => 'id']],
        ];
        foreach ($expect as [$kind, $name, $detail, $ext]) {
            $legacy = 'Bad Request: Wrong JSON data passed, Property "x" is Required, for the object App\\Dto\\Secret';
            [$status, $body, , $raw] = $this->render($this->controller(self::BASE),
                new BadRequestBindingException($kind, $name, $legacy), HttpStatus::$BAD_REQUEST);
            $this->assertSame(400, $status, $kind->value);
            $this->assertSame(self::BASE . 'bad-request', $body['type']);
            $this->assertSame('Bad request', $body['title']);
            $this->assertSame($detail, $body['detail'], $kind->value);
            $this->assertSame($ext, array_diff_key($body, array_flip(['type', 'title', 'status', 'detail', 'instance', 'code'])));
            $this->assertTrue(str_starts_with($body['code'], 'WINTER-WEB-00'), $kind->value . ': a specific WEB code');
            $this->assertFalse(str_contains($raw, 'Secret'), 'never the legacy text / class name');
        }
    }

    public function testAppHttpRestMessageOnlyControlCharsStripped(): void {
        [$status, $body] = $this->render($this->controller(),
            new HttpRestException(HttpStatus::$CONFLICT, "Order App\\Foo\\Bar\x07 exists"));
        $this->assertSame(409, $status);
        $this->assertSame('Order App\\Foo\\Bar exists', $body['detail']);
        [, $body] = $this->render($this->controller(),
            new HttpRestException(HttpStatus::$CONFLICT, str_repeat('é', 400)));
        $this->assertSame(300, mb_strlen($body['detail']));
    }

    public function testSubclassBuildProblemOverrideIsUsed(): void {
        $ctl = new class(new DefaultResponseRenderer(), new ProblemDetailsConfig(true)) extends ProblemDetailErrorController {
            protected function buildProblem(HttpStatus $status, ?\Throwable $t, HttpRequest $request): ProblemDetail {
                return ProblemDetail::forStatusAndDetail(422, 'from override');
            }
        };
        [$status, $body] = $this->render($ctl, new \RuntimeException('x'));
        $this->assertSame(422, $status);
        $this->assertSame('from override', $body['detail']);
    }

    public function testSubclassWithOwnConstructorRenders(): void {
        // A subclass need not call parent::__construct(): the config is looked up on first use.
        $ctl = new class extends ProblemDetailErrorController {
            public function __construct() {
                $this->renderer = new DefaultResponseRenderer();
            }
        };
        [$status, $body] = $this->render($ctl, new NotFoundProblemException('GET', '/x', 'nope'), HttpStatus::$NOT_FOUND);
        $this->assertSame(404, $status);
        $this->assertSame(404, $body['status'] ?? null, json_encode($body));
    }

    public function testMetricTypeLabelBucketsCustomTypes(): void {
        $typed = $this->controller(self::BASE);
        $blank = $this->controller();
        $nf = new NotFoundProblemException('GET', '/x', 'l');
        $this->assertSame('not-found', $typed->metricTypeLabel(new ProblemDetail(404, self::BASE . 'not-found'), $nf));
        $this->assertSame('not-found', $blank->metricTypeLabel(new ProblemDetail(404), $nf));
        // A customizer replaced the framework type: bucketed, never the URI.
        $this->assertSame('custom', $typed->metricTypeLabel(new ProblemDetail(404, 'https://evil.example/' . uniqid()), $nf));
        $app = new ErrorResponseException(new ProblemDetail(409, 'https://api.example.com/problems/insufficient-funds'));
        $this->assertSame('custom', $typed->metricTypeLabel($app->getBody(), $app));
        $this->assertSame('about:blank', $typed->metricTypeLabel(new ProblemDetail(500), new \RuntimeException()));
        $this->assertSame('validation-failed', $typed->metricTypeLabel(
            new ProblemDetail(400, self::BASE . 'validation-failed'), new ConstraintViolationException([])));
    }

    public function testCustomizerApplied(): void {
        $spy = new PSpyCustomizer(fn(ProblemDetail $p, HttpRequest $r, ?\Throwable $c) =>
            ProblemDetail::forStatusAndDetail(429, 'Daily quota reached.')->withInstance($p->getInstance()));
        $cause = new \RuntimeException('quota');
        [$status, $body] = $this->render($this->controller('', $spy), $cause);
        $this->assertSame(1, $spy->calls);
        $this->assertSame($cause, $spy->cause);
        $this->assertSame(429, $status);
        $this->assertSame(['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429,
            'detail' => 'Daily quota reached.', 'instance' => '/api/users/abc'], $body);
    }

    public function testCustomizerExceptionFallsBack(): void {
        $spy = new PSpyCustomizer(function (ProblemDetail $p) {
            $p->withDetail('half-done');
            throw new \LogicException('customizer bug');
        });
        $handler = new TestHandler(Level::Debug);
        LoggerManager::getLogger()->pushHandler($handler);
        try {
            [$status, $body] = $this->render($this->controller('', $spy),
                new NotFoundProblemException('GET', '/x', 'l'), HttpStatus::$NOT_FOUND);
        } finally {
            LoggerManager::getLogger()->popHandler();
        }
        $this->assertSame(404, $status);
        $this->assertSame('No endpoint for GET /x', $body['detail'], 'original problem, not the half-mutated copy');
        $msgs = implode("\n", array_map(fn($r) => $r->message, $handler->getRecords()));
        $this->assertTrue(str_contains($msgs, 'ProblemDetailCustomizer failed'), $msgs);

        // A customizer returning an out-of-range status: 500.
        $bad = new PSpyCustomizer(fn() => new ProblemDetail(302));
        [$status] = $this->render($this->controller('', $bad), null, HttpStatus::$BAD_REQUEST);
        $this->assertSame(500, $status);
    }

    public function testValidationErrorsExtension(): void {
        $e = new ConstraintViolationException([
            new ConstraintViolation('email', 'body', 'Email', 'must be a well-formed email address'),
            new ConstraintViolation('addresses[0].zip', 'body', 'Pattern', 'must be 5 digits'),
        ], true);
        // Phase B passes 500; the exception's own 400 wins.
        [$status, $body] = $this->render($this->controller(self::BASE), $e, HttpStatus::$INTERNAL_SERVER_ERROR);
        $this->assertSame(400, $status);
        $this->assertSame(self::BASE . 'validation-failed', $body['type']);
        $this->assertSame('Validation failed', $body['title']);
        $this->assertSame('2 field(s) are invalid', $body['detail']);
        $this->assertSame(['field' => 'email', 'in' => 'body', 'code' => 'Email',
            'message' => 'must be a well-formed email address'], $body['errors'][0]);
        $this->assertSame(true, $body['truncated']);
    }

    public function testContentTypeIsProblemJson(): void {
        [, , $res] = $this->render($this->controller(), new \RuntimeException());
        $this->assertSame('application/problem+json', $res->getHeaders()->getContentType());
        [, , $res] = $this->render($this->controller(), new UnsupportedMediaTypeException(
            HttpStatus::$UNSUPPORTED_MEDIA_TYPE, ['application/xml'], true, 'l'));
        $this->assertSame(415, $res->getStatus()->getValue());
    }

    public function testCorsHeadersPreserved(): void {
        $res = new ResponseEntity();
        $res->withHeader('Access-Control-Allow-Origin', 'https://app.example.com');
        $res->withHeader('Vary', 'Origin');
        [, , $res] = $this->render($this->controller(), new MethodNotAllowedException('DELETE', ['GET']),
            HttpStatus::$METHOD_NOT_ALLOWED, '/x', $res);
        $this->assertSame('https://app.example.com', $res->getHeaders()->getFirst('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $res->getHeaders()->getFirst('Vary'));
    }

    public function testTimestampAndInstanceOptions(): void {
        $ctl = new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true, '', false, true));
        [, $body] = $this->render($ctl, null, HttpStatus::$BAD_REQUEST);
        $this->assertFalse(array_key_exists('instance', $body));
        $this->assertTrue((bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['timestamp']));
    }

    public function testUnencodableDetailFallsBackToBareProblem(): void {
        $e = new ErrorResponseException(ProblemDetail::forStatusAndDetail(409, "bad \xC3\x28 utf8"));
        [$status, $body] = $this->render($this->controller(), $e);
        $this->assertSame(409, $status);
        $this->assertSame(['type' => 'about:blank', 'title' => 'Conflict', 'status' => 409], $body);
    }

    public function testInvalidTypeBaseUriFailsBoot(): void {
        try {
            new ProblemDetailsConfig(true, 'not a uri/');
            $this->assertTrue(false, 'must throw');
        } catch (\dev\winterframework\exception\InvalidSyntaxException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'typeBaseUri'));
        }
        $this->assertSame('urn:winter:problem:not-found', (new ProblemDetailsConfig(true, 'urn:winter:problem:'))->typeFor(FrameworkProblem::NOT_FOUND));
    }
}
