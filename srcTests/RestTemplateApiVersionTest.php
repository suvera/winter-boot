<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\test\web\client\RecordingTransport;
use dev\winterframework\web\client\ApiVersionInserter;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestRequestCustomizer;
use dev\winterframework\web\client\RestTemplate;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 10 §6.11: RestTemplate sends an API version through a request customizer. */
final class RestTemplateApiVersionTest extends TestCase {

    private static function template(RecordingTransport $t, ?ApiVersionInserter $inserter, ?string $default = null): RestTemplate {
        $r = new RestTemplate($t);
        $r->setApiVersionInserter($inserter);
        if ($default !== null) {
            $r->setDefaultApiVersion($default);
        }
        return $r;
    }

    private static function transport(int $n = 1): RecordingTransport {
        $t = new RecordingTransport();
        for ($i = 0; $i < $n; $i++) {
            $t->respondJson(200, []);
        }
        return $t;
    }

    public function testHeaderInserter(): void {
        $t = self::transport(2);
        $r = self::template($t, ApiVersionInserter::header('API-Version'), '1.1');
        $r->getForObject('https://svc.test/orders/7');
        $this->assertSame('1.1', $t->lastRequest()->header('API-Version'));
        $r->withApiVersion('v2')->getForObject('https://svc.test/orders/7');
        $this->assertSame('v2', $t->lastRequest()->header('API-Version'));
    }

    public function testQueryInserter(): void {
        $t = self::transport();
        self::template($t, ApiVersionInserter::query('version'), '2')->getForObject('https://svc.test/orders?a=b');
        $this->assertSame('https://svc.test/orders?a=b&version=2', $t->lastRequest()->url);
        $this->assertSame('https://x.test/a?k=v&version=1.0#top', ApiVersionInserter::withQueryParam('https://x.test/a?k=v#top', 'version', '1.0'));
    }

    public function testPathInserter(): void {
        $t = self::transport();
        self::template($t, ApiVersionInserter::path(1), '2.0')->getForObject('https://svc.test/api/orders/7?x=1');
        $this->assertSame('https://svc.test/api/v2.0/orders/7?x=1', $t->lastRequest()->url);
        $this->assertSame('https://x.test/v1', ApiVersionInserter::withPathSegment('https://x.test', 0, 'v1'));
        $this->assertSame('https://x.test/a/v1', ApiVersionInserter::withPathSegment('https://x.test/a', 5, 'v1'));
    }

    /** A version the request already carries is kept: the template's version is only the default. */
    public function testRequestsOwnVersionWins(): void {
        $t = self::transport(4);
        $header = self::template($t, ApiVersionInserter::header('API-Version'), '2');
        $header->getForObject('https://svc.test/x', 'array', [], ['api-version' => '1']);
        $this->assertSame('1', $t->lastRequest()->header('API-Version'));
        self::template($t, ApiVersionInserter::query('version'), '2')->getForObject('https://svc.test/x?version=1');
        $this->assertSame('https://svc.test/x?version=1', $t->lastRequest()->url);
        self::template($t, ApiVersionInserter::path(0), '2')->getForObject('https://svc.test/v1/x');
        $this->assertSame('https://svc.test/v1/x', $t->lastRequest()->url);
        self::template($t, ApiVersionInserter::path(0), '2')->getForObject('https://svc.test/x');
        $this->assertSame('https://svc.test/v2/x', $t->lastRequest()->url);
    }

    public function testStreamingCallsGetTheVersion(): void {
        $t = (new RecordingTransport())->respondStream(200, ['a', 'b']);
        $r = self::template($t, ApiVersionInserter::header('API-Version'), '1.2');
        $r->exchangeStream('GET', 'https://svc.test/feed', null, fn(string $chunk) => null);
        $this->assertSame('1.2', $t->lastRequest()->header('API-Version'));
        $this->assertTrue($t->lastRequest()->streamed);
    }

    public function testWithApiVersionDoesNotMutateShared(): void {
        $t = self::transport(3);
        $shared = self::template($t, ApiVersionInserter::header('API-Version'));
        $before = $shared->getRequestCustomizers();
        $v3 = $shared->withApiVersion('3');
        $this->assertSame($before, $shared->getRequestCustomizers());
        $this->assertTrue($v3->getTransport() === $shared->getTransport(), 'the clone shares the transport');
        $shared->getForObject('https://svc.test/x');
        $this->assertNull($t->lastRequest()->header('API-Version'), 'no default: no header');
        $v3->getForObject('https://svc.test/x');
        $this->assertSame('3', $t->lastRequest()->header('API-Version'));
        $shared->getForObject('https://svc.test/x');
        $this->assertNull($t->lastRequest()->header('API-Version'));
    }

    public function testInvalidClientVersionThrowsBeforeIo(): void {
        $t = self::transport();
        $r = self::template($t, ApiVersionInserter::header('API-Version'));
        foreach (["1\r\nX-Evil: 1", '../admin', '1.2.3.4', 'latest', str_repeat('1', 40)] as $bad) {
            $code = null;
            try {
                $r->withApiVersion($bad);
            } catch (RestClientException $e) {
                $code = ErrorCodes::codeOf($e);
            }
            $this->assertSame('WINTER-APIVER-0007', $code, json_encode($bad));
        }
        $this->assertSame([], $t->getRequests(), 'nothing was sent');
        $this->assertSame('WINTER-APIVER-0007', ErrorCodes::codeOf(self::caught(fn() => ApiVersionInserter::header("A\nB"))));
    }

    public function testNoInserterIsANoOp(): void {
        $t = self::transport();
        $r = new RestTemplate($t);
        $r->setDefaultApiVersion('2');
        $r->withApiVersion('2')->getForObject('https://svc.test/x');
        $this->assertNull($t->lastRequest()->header('API-Version'));
        $this->assertSame([], $r->getRequestCustomizers());
    }

    public function testInserterIsARequestCustomizerKeptInOrder(): void {
        $first = new class implements RestRequestCustomizer {
            public function customize(\dev\winterframework\web\client\RestRequestSpec $spec): \dev\winterframework\web\client\RestRequestSpec {
                return $spec->withHeader('X-First', '1');
            }
        };
        $r = new RestTemplate(self::transport());
        $r->addRequestCustomizer($first);
        $r->setApiVersionInserter(ApiVersionInserter::header('API-Version'));
        $r->setDefaultApiVersion('1');
        $r->setApiVersionInserter(ApiVersionInserter::query('v'));
        $list = $r->getRequestCustomizers();
        $this->assertSame(2, count($list));
        $this->assertTrue($list[0] === $first);
        $this->assertTrue($list[1] instanceof ApiVersionInserter);
        $this->assertSame('1', $list[1]->getVersion(), 'the default carries over to a new inserter');
        $this->assertSame(ApiVersionInserter::QUERY, $list[1]->getInsert());
        $r->setApiVersionInserter(null);
        $this->assertSame([$first], $r->getRequestCustomizers());
    }

    public function testDefaultFromProperties(): void {
        $r = new RestTemplate(self::transport());
        ApiVersionInserter::configure($r, ['insert' => 'path', 'index' => 0, 'default' => '2'], 'winter.rest.api-version');
        $this->assertSame('2', $r->getApiVersionInserter()->getVersion());
        $this->assertSame(ApiVersionInserter::PATH, $r->getApiVersionInserter()->getInsert());
        foreach ([['insert' => 'mediaType'], ['insert' => 'header', 'default' => 1.1], ['insert' => 'path', 'index' => 'x'],
                     ['default' => '1'], ['insert' => 'header', 'bogus' => 1], ['insert' => 'header', 'default' => 'v']] as $bad) {
            $e = self::caught(fn() => ApiVersionInserter::configure(new RestTemplate(), $bad, 'winter.rest.api-version'));
            $this->assertSame('WINTER-APIVER-0005', ErrorCodes::codeOf($e), json_encode($bad) . ': ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> the RESULT or BOOTFAIL payload of a headless boot */
    private static function boot(array $props): array {
        $cmd = [PHP_BINARY, __DIR__ . '/fixtures/headless-boot.php', 'winterBootTests\\fixtures\\headlessapp\\HeadlessApp',
            'winterBootTests\\fixtures\\headlessapp\\ApiVersionRestMain'];
        $env = getenv();
        $env['RESTAV_PROPS'] = json_encode($props);
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $exit = proc_close($proc);
        if ($exit !== 0 || preg_match('/^(RESULT|BOOTFAIL) (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('exit ' . $exit . ': ' . substr($out, -2000));
        }
        return json_decode($m[2], true) + ['_kind' => $m[1]];
    }

    /** The default RestTemplate bean reads winter.rest.api-version.* at boot; a bad value stops startup. */
    public function testBeanConfiguredFromProperties(): void {
        $r = self::boot([]);
        $this->assertSame(['insert' => null, 'version' => null, '_kind' => 'RESULT'], $r);
        $r = self::boot(['winter.rest.api-version.insert' => 'query', 'winter.rest.api-version.default' => '2.1']);
        $this->assertSame(['insert' => 'query', 'version' => '2.1', '_kind' => 'RESULT'], $r);
        $r = self::boot(['winter.rest.api-version.insert' => 'header', 'winter.rest.api-version.default' => 'latest']);
        $this->assertSame('BOOTFAIL', $r['_kind']);
        $this->assertSame('WINTER-APIVER-0005', $r['code'], $r['message']);
    }

    private static function caught(callable $fn): \Throwable {
        try {
            $fn();
        } catch (\Throwable $e) {
            return $e;
        }
        throw new AssertionFailed('expected an exception');
    }
}
