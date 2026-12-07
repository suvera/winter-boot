<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';
require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use Prometheus\Storage\InMemory;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Fixtures\Problem\PSpyCustomizer;
use winterBootTests\Fixtures\Validation\VUserController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** Problem details end to end through a real DispatcherServlet. */
final class ProblemDetailsDispatcherTest extends TestCase {

    private const BASE = 'https://api.example.com/problems/';

    private function harness(string $adapter = \dev\winterframework\io\metrics\prometheus\NoAdapter::class): DispatcherHarness {
        return new DispatcherHarness(
            [PController::class, PApiController::class, VUserController::class],
            [],
            [],
            new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true, self::BASE)),
            null,
            [],
            $adapter
        );
    }

    public function testBindingErrorsAreProblems(): void {
        $h = $this->harness();
        [$status, $body, $res, $raw] = $h->call('POST', '/pd/body', [], null, [], '{"x":1}', 'application/json');
        $this->assertSame(400, $status);
        $this->assertSame('application/problem+json', $res->getHeaders()->getContentType());
        $this->assertSame([
            'type' => self::BASE . 'bad-request',
            'title' => 'Bad request',
            'status' => 400,
            'detail' => 'The request body does not match the expected structure',
            'instance' => '/pd/body',
            'code' => 'WINTER-WEB-0013',
        ], $body);
        $this->assertFalse(str_contains($raw, 'PBody'), 'no DTO class name');

        [, $body] = $h->call('POST', '/pd/body', [], null, [], '{bad', 'application/json');
        $this->assertSame('The request body is not valid JSON', $body['detail']);
        [, $body] = $h->call('GET', '/pd/q', ['n' => 'abc']);
        $this->assertSame(['Parameter "n" has an invalid value', 'n'], [$body['detail'], $body['parameter']]);
        [, $body] = $h->call('GET', '/pd/items/99999999999999999999');
        $this->assertSame(['Parameter "id" has an invalid value', 'id'], [$body['detail'], $body['parameter']]);
        [, $body] = $h->call('GET', '/pd/missing');
        $this->assertSame(['Required parameter "nobody" is missing', 'nobody'], [$body['detail'], $body['parameter']]);
        [$status, $body] = $h->call('GET', '/pd/nowhere?token=secret');
        $this->assertSame(404, $status);
        $this->assertSame('/pd/nowhere', $body['instance']);
    }

    public function testValidationBothPhasesAreProblems(): void {
        $h = $this->harness();
        // Phase A (built-in): handleError(400).
        [$status, $body] = $h->call('POST', '/v/signup', [], ['username' => ' ']);
        $this->assertSame(400, $status);
        $this->assertSame(self::BASE . 'validation-failed', $body['type']);
        $this->assertSame('username', $body['errors'][0]['field']);
        $this->assertSame('NotBlank', $body['errors'][0]['code']);
        // Phase B (custom, thrown inside the endpoint try): same 400 problem.
        [$status, $body] = $h->call('POST', '/v/signup', [], ['username' => 'taken']);
        $this->assertSame(400, $status);
        $this->assertSame(self::BASE . 'validation-failed', $body['type']);
        $this->assertSame('1 field(s) are invalid', $body['detail']);
        $this->assertSame('UsernameAvailable', $body['errors'][0]['code']);
    }

    public function testErrorResponseExceptionThroughDispatcher(): void {
        [$status, $body, $res] = $this->harness()->call('GET', '/pa/funds');
        $this->assertSame(409, $status);
        $this->assertSame([
            'type' => 'https://api.example.com/problems/insufficient-funds',
            'title' => 'Insufficient funds',
            'status' => 409,
            'detail' => 'Your balance is too low for this withdrawal.',
            'instance' => '/pa/funds',
            'balance' => 30,
            'code' => 'WINTER-APP-0000',
        ], $body);
        $this->assertSame('120', $res->getHeaders()->getFirst('Retry-After'));
    }

    public function testCustomizerBeanLookedUpByName(): void {
        $h = $this->harness();
        $spy = new PSpyCustomizer(fn(ProblemDetail $p) => $p->withProperty('traceRef', 'abc'));
        $h->appCtx->byName[ProblemDetailErrorController::CUSTOMIZER_BEAN] = $spy;
        [, $body] = $h->call('GET', '/pd/boom');
        $this->assertSame(1, $spy->calls);
        $this->assertSame('abc', $body['traceRef']);
        $this->assertTrue($spy->cause instanceof \RuntimeException);
    }

    public function testErrorResponsesCounted(): void {
        $h = $this->harness(InMemory::class);
        $h->call('GET', '/pd/nowhere');
        $h->call('GET', '/pd/nowhere/2');
        $h->call('GET', '/pa/funds');
        $h->call('GET', '/pd/boom');
        /** @var PrometheusMetricRegistry $m */
        $m = $h->appCtx->byClass[PrometheusMetricRegistry::class];
        $text = $m->getFormatted();
        $this->assertTrue(str_contains($text, 'http_error_responses{status="404",type="not-found",error_code="WINTER-WEB-0001"} 2'), $text);
        $this->assertTrue(str_contains($text, 'http_error_responses{status="409",type="custom",error_code="WINTER-APP-0000"} 1'), $text);
        $this->assertTrue(str_contains($text, 'http_error_responses{status="500",type="about:blank",error_code="WINTER-WEB-0500"} 1'), $text);
        $this->assertFalse(str_contains($text, 'insufficient-funds'), 'never an app type URI');
    }
}
