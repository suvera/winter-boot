<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';

use dev\winterframework\core\web\error\DefaultErrorController;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/**
 * Characterization: with problem details off (the default) the error
 * bodies are byte-identical to the code before problem details (golden
 * strings captured from commit cc539af, so the path-variable overflow 400
 * is already 2.4 behaviour; timestamp normalised). Only the consumes
 * message changed, see ConsumesMessageSanitizeTest.
 */
final class ErrorFormatDefaultUnchangedTest extends TestCase {

    /** includeCode off: the opt-out restores the pre-2.4 bodies byte for byte (doc 15 §6.3). */
    private function legacy(array $props = []): DispatcherHarness {
        return new DispatcherHarness([PController::class, PApiController::class], $props + ['winter.web.error.includeCode' => false]);
    }

    /** @return array{0: int, 1: string} status, body with the timestamp normalised */
    private function hit(DispatcherHarness $h, string $m, string $uri, array $q, ?string $body, ?string $ct): array {
        [$status, , $res, $raw] = $h->call($m, $uri, $q, null, [], $body, $ct);
        $this->assertSame('application/json', $res->getHeaders()->getContentType());
        return [$status, (string)preg_replace('/"timestamp":"[^"]+"/', '"timestamp":"T"', $raw)];
    }

    public function testLegacy404BodyByteIdentical(): void {
        $h = $this->legacy();
        [$s, $raw] = $this->hit($h, 'GET', '/pd/nowhere/x', [], null, null);
        $this->assertSame(404, $s, '404');
        $this->assertSame('{"timestamp":"T","status":404,"message":"Not Found","error":"Could not find Requested URI [GET]pd\\/nowhere\\/x"}', $raw, '404');
    }

    public function testLegacyBindingErrorBodyByteIdentical(): void {
        $h = $this->legacy();
        [$s, $raw] = $this->hit($h, 'GET', '/pd/q', [], null, null);
        $this->assertSame(400, $s, 'paramMissing');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: parameter \\"n\\" is required."}', $raw, 'paramMissing');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/q', ['n' => 'abc'], null, null);
        $this->assertSame(400, $s, 'paramInvalidStr');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: Invalid value for parameter \\"n\\"."}', $raw, 'paramInvalidStr');
        [$s, $raw] = $this->hit($h, 'POST', '/pd/body', [], '{bad', 'application/json');
        $this->assertSame(400, $s, 'bodyInvalidJson');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: Invalid JSON, Invalid JSON string"}', $raw, 'bodyInvalidJson');
        [$s, $raw] = $this->hit($h, 'POST', '/pd/body', [], '{"x":1}', 'application/json');
        $this->assertSame(400, $s, 'bodyBinding');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: Wrong JSON data passed, Property \\"name\\" is Required, for the object winterBootTests\\\\Fixtures\\\\Problem\\\\PBody"}', $raw, 'bodyBinding');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/missing', [], null, null);
        $this->assertSame(400, $s, 'missing');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: Missing parameter nobody"}', $raw, 'missing');
        [$s, $raw] = $this->hit($h, 'POST', '/pd/xml', [], '{}', 'application/json');
        $this->assertSame(400, $s, 'consumesJson');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: expected request types [application\\/xml, but got \\"application\\/json\\""}', $raw, 'consumesJson');
        [$s, $raw] = $this->hit($h, 'POST', '/pd/xml', [], '{}', '');
        $this->assertSame(400, $s, 'consumesNone');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: expected request types [application\\/xml, but got \\"\\""}', $raw, 'consumesNone');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/items/99999999999999999999', [], null, null);
        $this->assertSame(400, $s, 'pathOverflow');
        $this->assertSame('{"timestamp":"T","status":400,"message":"Bad Request","error":"Bad Request: Invalid value for path variable \\"id\\""}', $raw, 'pathOverflow');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/rest4', [], null, null);
        $this->assertSame(409, $s, 'rest4');
        $this->assertSame('{"timestamp":"T","status":409,"message":"Conflict","error":"Order App\\\\Foo\\\\Bar\\u0007 exists"}', $raw, 'rest4');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/rest5', [], null, null);
        $this->assertSame(503, $s, 'rest5');
        $this->assertSame('{"timestamp":"T","status":503,"message":"Service Unavailable","error":"db host 10.0.0.7 down"}', $raw, 'rest5');
        [$s, $raw] = $this->hit($h, 'GET', '/pd/boom', [], null, null);
        $this->assertSame(500, $s, 'boom');
        $this->assertSame('{"timestamp":"T","status":500,"message":"Internal Server Error","error":null}', $raw, 'boom');
    }

    public function testProblemDetailsOffByDefault(): void {
        $h = $this->legacy();
        $this->assertTrue($h->appCtx->beanByName('errorController') instanceof DefaultErrorController);
        [$s, , $res] = $h->call('DELETE', '/pd/items/5');
        $this->assertSame(404, $s, 'strictStatusCodes off: wrong method stays 404');
        $this->assertSame(null, $res->getHeaders()->getFirst('Allow'));
        // The builder picks DefaultErrorController unless enabled.
        $this->assertFalse(\dev\winterframework\web\problem\ProblemDetailsConfig::fromProperties(
            new McpTestProps([]))->enabled);
    }

    public function testLegacyErrorResponseExceptionShowsTitleDropsDetail(): void {
        $h = $this->legacy();
        [$s, $raw] = $this->hit($h, 'GET', '/pa/funds', [], null, null);
        $this->assertSame(409, $s);
        $this->assertSame('{"timestamp":"T","status":409,"message":"Conflict","error":"Insufficient funds"}', $raw);
        [, , $res] = $h->call('GET', '/pa/funds');
        $this->assertSame('120', $res->getHeaders()->getFirst('Retry-After'), 'headers in legacy mode too');
    }
}
