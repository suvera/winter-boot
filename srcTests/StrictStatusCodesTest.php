<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';

use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\DeleteMapping;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\util\log\LoggerManager;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

#[RestController]
class StrictAllowController {
    #[GetMapping(path: '/pd-allow/items/{id}')]
    public function get(#[PathVariable] int $id): void {
    }

    #[DeleteMapping(path: '/pd-allow/items/{id}')]
    public function delete(#[PathVariable] int $id): void {
    }

    #[PostMapping(path: '/pd-allow/items')]
    public function create(): void {
    }
}

final class StrictStatusCodesTest extends TestCase {

    private const STRICT = ['winter.web.strictStatusCodes' => true];

    private function harness(array $props = [], bool $problems = false): DispatcherHarness {
        $ctl = $problems
            ? new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true))
            : null;
        return new DispatcherHarness([PController::class, PApiController::class], $props, [], $ctl);
    }

    public function testWrongMethodIs404ByDefault(): void {
        [$status, , $res] = $this->harness()->call('DELETE', '/pd/items/5');
        $this->assertSame(404, $status);
        $this->assertSame(null, $res->getHeaders()->getFirst('Allow'));
    }

    public function testWrongMethodIs405WithAllowWhenStrict(): void {
        [$status, $body, $res] = $this->harness(self::STRICT, true)->call('DELETE', '/pd/items/5');
        $this->assertSame(405, $status);
        $this->assertSame('GET, PUT', $res->getHeaders()->getFirst('Allow'));
        $this->assertSame('Method DELETE is not supported here', $body['detail']);
        $this->assertSame(['GET', 'PUT'], $body['allowed']);
        // A method token that is not a plain word is never echoed.
        [, $body] = $this->harness(self::STRICT, true)->call('X<b>', '/pd/items/5');
        $this->assertSame('Method UNKNOWN is not supported here', $body['detail']);
    }

    public function testAllowHeaderPresentInLegacyMode(): void {
        [$status, $body, $res] = $this->harness(self::STRICT)->call('DELETE', '/pd/items/5');
        $this->assertSame(405, $status);
        $this->assertSame('GET, PUT', $res->getHeaders()->getFirst('Allow'));
        $this->assertSame(['timestamp', 'status', 'message', 'error', 'code'], array_keys($body));
        $this->assertSame('Method Not Allowed', $body['message']);
    }

    public function testAcceptPostHeaderOn415ForPost(): void {
        [$status, $body, $res] = $this->harness(self::STRICT, true)->call('POST', '/pd/xml', [], null, [], '{}', 'application/json');
        $this->assertSame(415, $status);
        $this->assertSame('application/xml', $res->getHeaders()->getFirst('Accept-Post'));
        $this->assertSame(['application/xml'], $body['supported']);
        $this->assertSame('Expected one of application/xml', $body['detail']);
        // Not strict: 400 and no Accept-Post.
        [$status, , $res] = $this->harness([], true)->call('POST', '/pd/xml', [], null, [], '{}', 'application/json');
        $this->assertSame(400, $status);
        $this->assertSame(null, $res->getHeaders()->getFirst('Accept-Post'));
    }

    public function testHeaderWithCrlfSkippedNotThrown(): void {
        $handler = new TestHandler(Level::Debug);
        LoggerManager::getLogger()->pushHandler($handler);
        try {
            [$status, $body, $res] = $this->harness([], true)->call('GET', '/pa/crlf');
        } finally {
            LoggerManager::getLogger()->popHandler();
        }
        $this->assertSame(429, $status);
        $this->assertSame('Too Many Requests', $body['title']);
        $this->assertSame('5', $res->getHeaders()->getFirst('Retry-After'));
        $this->assertSame(null, $res->getHeaders()->getFirst('X-A'));
        $logs = implode("\n", array_map(fn($r) => $r->message, $handler->getRecords()));
        $this->assertTrue(str_contains($logs, 'Skipped invalid error response header "X-A"'), $logs);
        $this->assertFalse(str_contains($logs, 'secret-value'), 'never the header value');
    }

    public function testMissingContentTypeIs415WhenStrict(): void {
        [$status, , $res] = $this->harness(self::STRICT)->call('POST', '/pd/xml', [], null, [], '{}', '');
        $this->assertSame(415, $status);
        $this->assertSame('application/xml', $res->getHeaders()->getFirst('Accept-Post'));
    }

    public function testUnknownPathStill404WhenStrict(): void {
        [$status, $body, $res] = $this->harness(self::STRICT, true)->call('GET', '/pd/nothing/here');
        $this->assertSame(404, $status);
        $this->assertSame(null, $res->getHeaders()->getFirst('Allow'));
        $this->assertSame('No endpoint for GET /pd/nothing/here', $body['detail']);
    }

    public function testConsumesMismatch400ByDefault415WhenStrict(): void {
        [$status] = $this->harness()->call('POST', '/pd/xml', [], null, [], '{}', 'text/plain');
        $this->assertSame(400, $status);
        [$status, $body] = $this->harness(self::STRICT)->call('POST', '/pd/xml', [], null, [], '{}', 'text/plain');
        $this->assertSame(415, $status);
        $this->assertSame('Unsupported Media Type', $body['message']);
    }

    public function testAllowedMethodsHelper(): void {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        foreach (['get' => GetMapping::class, 'delete' => DeleteMapping::class, 'create' => PostMapping::class] as $m => $attr) {
            $ref = RefMethod::getInstance(new \ReflectionMethod(StrictAllowController::class, $m));
            foreach ($ref->getAttributes($attr) as $a) {
                $mapping = $a->newInstance();
                $mapping->init($ref);
                $reg->put($mapping);
            }
        }
        $cache = new \ReflectionProperty(WinterRequestMappingRegistry::class, 'cachedPaths');
        $before = count($cache->getValue());
        $this->assertSame(['DELETE', 'GET'], $reg->allowedMethods('/pd-allow/items/7'));
        $this->assertSame(['POST'], $reg->allowedMethods('pd-allow//items/'));
        $this->assertSame([], $reg->allowedMethods('/pd-allow/items/abc'), 'int placeholder does not match');
        $this->assertSame([], $reg->allowedMethods('/pd-allow/nothing'));
        $this->assertSame($before, count($cache->getValue()), 'misses never fill the path cache');
        // The pure helper over a hand-made trie.
        $this->assertSame(['GET', 'PATCH'], WinterRequestMappingRegistry::allowedMethodsIn([
            'PATCH' => ['a' => ['<mapping>' => [null, '']]],
            'GET' => ['a' => ['<mapping>' => [null, '']]],
            'PUT' => ['b' => ['<mapping>' => [null, '']]],
        ], '/a'));
    }
}
