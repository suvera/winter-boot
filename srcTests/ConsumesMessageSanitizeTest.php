<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';

use dev\winterframework\core\web\DispatcherServlet;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/**
 * The consumes-mismatch error never reflects the raw request Content-Type
 * (Security, both error formats): only a well-formed media type, without
 * parameters and lowercased; anything else reads "unsupported".
 */
final class ConsumesMessageSanitizeTest extends TestCase {

    private function errorFor(string $contentType): string {
        $h = new DispatcherHarness([PController::class]);
        [$status, $body] = $h->call('POST', '/pd/xml', [], null, [], '{}', $contentType);
        $this->assertSame(400, $status);
        return (string)$body['error'];
    }

    private static function expected(string $got): string {
        return 'Bad Request: expected request types [application/xml, but got "' . $got . '"';
    }

    public function testPlainContentTypeMessageUnchanged(): void {
        $this->assertSame(self::expected('application/json'), $this->errorFor('application/json'));
        $this->assertSame(self::expected(''), $this->errorFor(''));
        // A matching type still passes.
        $h = new DispatcherHarness([PController::class]);
        [$status] = $h->call('POST', '/pd/xml', [], null, [], '<a/>', 'application/xml; charset=utf-8');
        $this->assertSame(200, $status);
    }

    public function testParameterizedContentTypeReducedToMediaType(): void {
        $this->assertSame(self::expected('application/json'), $this->errorFor('application/json; charset=UTF-8'));
        $this->assertSame(self::expected('text/plain'), $this->errorFor('Text/Plain'));
        $this->assertSame(self::expected('application/vnd.api+json'), $this->errorFor(' application/vnd.api+json ;v=1'));
    }

    public function testMaliciousContentTypeNotReflected(): void {
        foreach (['text/html<script>', str_repeat('a', 2048) . '/b', 'nonsense', "text/pl\x07ain",
                     '"/"', 'a/b/c'] as $evil) {
            $msg = $this->errorFor($evil);
            $this->assertSame(self::expected('unsupported'), $msg, var_export(substr($evil, 0, 40), true));
        }
        // CR/LF never reach a request object (header parsing refuses them); the helper still rejects them.
        $this->assertSame('unsupported', DispatcherServlet::mediaTypeForMessage("text/plain\r\nX-Evil: 1"));
        $this->assertSame('unsupported', DispatcherServlet::mediaTypeForMessage("text/plain\nx"));
        $this->assertSame('', DispatcherServlet::mediaTypeForMessage(''));
    }
}
