<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;
use dev\winterframework\web\problem\ErrorResponse;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ResponseHeadersSource;
use InvalidArgumentException;
use winterBootTests\Support\TestCase;

final class ProblemDetailTest extends TestCase {

    private function throws(callable $fn, string $label): void {
        try {
            $fn();
            $this->assertTrue(false, $label . ': expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    public function testJsonSerializeOrderAndOmitsNulls(): void {
        $p = (new ProblemDetail(409, 'https://x.example/p/conflict', 'Conflict here'))
            ->withProperty('zeta', 1)
            ->withProperty('alpha', 'a');
        $this->assertSame(
            '{"type":"https://x.example/p/conflict","title":"Conflict here","status":409,"zeta":1,"alpha":"a"}',
            json_encode($p, JSON_UNESCAPED_SLASHES)
        );
        $p->withInstance('/orders/1')->withDetail('Order exists');
        $this->assertSame(
            ['type', 'title', 'status', 'detail', 'instance', 'zeta', 'alpha'],
            array_keys($p->jsonSerialize())
        );
    }

    public function testAboutBlankTitleDefaultsToReasonPhrase(): void {
        $p = ProblemDetail::forStatus(404);
        $this->assertSame(['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404], $p->jsonSerialize());
        $this->assertSame(null, $p->getTitle(), 'getter returns the title as set');
        // A typed problem without title has no title member.
        $typed = new ProblemDetail(404, 'urn:x:gone');
        $this->assertFalse(array_key_exists('title', $typed->jsonSerialize()));
        $this->assertSame('Bad Request', ProblemDetail::forStatus(HttpStatus::$BAD_REQUEST)->jsonSerialize()['title']);
    }

    public function testReservedExtensionNameRejected(): void {
        foreach (ProblemDetail::RESERVED as $name) {
            $this->throws(fn() => ProblemDetail::forStatus(400)->withProperty($name, 1), $name);
        }
    }

    public function testInvalidExtensionNameRejected(): void {
        foreach (['', '1abc', 'a-b', 'a b', 'ä', str_repeat('a', 65), "a\n"] as $name) {
            $this->throws(fn() => ProblemDetail::forStatus(400)->withProperty($name, 1), var_export($name, true));
        }
        ProblemDetail::forStatus(400)->withProperty('Retry_after2', 1)->withProperty(str_repeat('a', 64), 1);
        $this->assertTrue(true);
    }

    public function testNonEncodableExtensionRejected(): void {
        $fh = fopen('php://memory', 'r');
        $this->throws(fn() => ProblemDetail::forStatus(400)->withProperty('res', $fh), 'resource');
        $this->throws(fn() => ProblemDetail::forStatus(400)->withProperty('bad', "\xC3\x28"), 'invalid UTF-8');
        $this->throws(fn() => ProblemDetail::forStatus(400)->withProperty('nan', NAN), 'NAN');
        fclose($fh);
    }

    public function testErrorResponseExceptionCarriesBodyAndHeaders(): void {
        $body = ProblemDetail::forStatusAndDetail(409, 'Too low')->withTitle('Insufficient funds');
        $e = new ErrorResponseException($body, ['Retry-After' => '120']);
        $this->assertTrue($e instanceof HttpRestException);
        $this->assertTrue($e instanceof ErrorResponse);
        $this->assertTrue($e instanceof ResponseHeadersSource);
        $this->assertSame($body, $e->getBody());
        $this->assertSame(409, $e->getStatusCode());
        $this->assertSame(409, $e->getStatus()->getValue());
        $this->assertSame(['Retry-After' => '120'], $e->getResponseHeaders());
        $this->assertSame('Insufficient funds', $e->getMessage(), 'message = title');
        $this->assertSame('Service Unavailable', (new ErrorResponseException(ProblemDetail::forStatus(503)))->getMessage(),
            'message = reason phrase without a title');
    }

    public function testConstructorRejectsInvalidTypeAndProperties(): void {
        $this->throws(fn() => new ProblemDetail(400, 'not a uri'), 'type with space');
        $this->throws(fn() => new ProblemDetail(400, '/relative/path'), 'relative type');
        $this->throws(fn() => new ProblemDetail(400, "https://x\r\n"), 'CRLF type');
        $this->throws(fn() => new ProblemDetail(400, "urn:x:y\n"), 'trailing newline type');
        $this->throws(fn() => new ProblemDetail(400, properties: ['status' => 1]), 'reserved property');
        $this->throws(fn() => new ProblemDetail(400, properties: ['ok' => fopen('php://memory', 'r')]), 'resource');
        $this->throws(fn() => new ProblemDetail(99), 'status 99');
        $this->throws(fn() => new ProblemDetail(600), 'status 600');
        $this->throws(fn() => ProblemDetail::forStatus(400)->withType('x'), 'withType');
        $ok = new ProblemDetail(400, 'urn:winter:problem:x', properties: ['a' => [1, 2]]);
        $this->assertSame(['a' => [1, 2]], $ok->getProperties());
    }

    public function testResponseEntityProblem(): void {
        $r = ResponseEntity::problem(ProblemDetail::forStatus(401));
        $this->assertSame(401, $r->getStatus()->getValue());
        $this->assertSame(MediaType::APPLICATION_PROBLEM_JSON, $r->getHeaders()->getContentType());
        $this->assertSame(['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401],
            $r->getBody()->jsonSerialize());

        // The interceptor pattern from the docs: merge into the live response.
        HttpStatus::init();
        $live = new ResponseEntity();
        $live->merge(ResponseEntity::problem(ProblemDetail::forStatusAndDetail(403, 'Not your order')));
        $live->withHeader('WWW-Authenticate', 'Bearer');
        $this->assertSame(403, $live->getStatus()->getValue());
        $this->assertSame(MediaType::APPLICATION_PROBLEM_JSON, $live->getHeaders()->getContentType());
        $this->assertSame('Not your order', $live->getBody()->getDetail());
        $this->assertSame('Bearer', $live->getHeaders()->getFirst('WWW-Authenticate'));
    }
}
