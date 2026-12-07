<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/httpclient/GitHubFixtures.php';
require_once __DIR__ . '/fixtures/httpclient/InvalidClients.php';

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\test\error\ErrorCodeAssert;
use dev\winterframework\test\web\client\HttpExchangeTestFactory;
use dev\winterframework\test\web\client\RecordingTransport;
use dev\winterframework\util\concurrent\CancellationToken;
use Throwable;
use winterBootTests\Fixtures\HttpClient\GitHubClient;
use winterBootTests\Fixtures\HttpClient\Invalid\CancellableClient;
use winterBootTests\Support\TestCase;

/** Doc 08 §6.6 item 5: HTTPCL codes on every boot, mapping and test-kit error; statuses keep REST codes. */
final class HttpExchangeErrorCodeTest extends TestCase {

    private function code(callable $fn): string {
        try {
            $fn();
        } catch (Throwable $e) {
            return ErrorCodes::codeOf($e);
        }
        throw new \LogicException('nothing thrown');
    }

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([HttpClError::class], ['HTTPCL']);
        $src = dirname(__DIR__) . '/src';
        foreach (['/web/client/exchange', '/stereotype/web/client', '/test/web/client', '/schema'] as $dir) {
            $scan = ErrorCodeAssert::scanDirectory($src . $dir);
            $this->assertSame([], $scan['uncoded'], $dir);
            $this->assertSame([], $scan['dynamic'], $dir);
        }
        foreach (HttpClError::cases() as $case) {
            $this->assertFalse($case->isClientVisible(), $case->name);
        }
        $t = (new RecordingTransport())->respond(503);
        $c = HttpExchangeTestFactory::create(GitHubClient::class, $t, 'https://api.test');
        $this->assertSame('WINTER-REST-0004', $this->code(fn() => $c->getRepo('a', 'b')));
        $this->assertSame('WINTER-HTTPCL-0030', $this->code(fn() => $c->getRepo('a', 'b')));
        $t = new RecordingTransport();
        $cc = HttpExchangeTestFactory::create(CancellableClient::class, $t);
        $token = new CancellationToken();
        $token->cancel();
        $this->assertSame('WINTER-HTTPCL-0021', $this->code(fn() => $cc->get($token)));
        $this->assertSame([], $t->getRequests(), 'a cancelled call is never sent');
    }
}
