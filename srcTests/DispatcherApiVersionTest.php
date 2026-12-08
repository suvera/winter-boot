<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';
require_once __DIR__ . '/McpServerTest.php';

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\format\DefaultResponseRenderer;
use dev\winterframework\core\web\route\WinterRequestMappingRegistry;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersioning;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

#[RestController]
#[RequestMapping(path: '/avd')]
class AvdController {
    #[GetMapping(path: '/orders/{id}', version: '1.0+')]
    public function v1(#[PathVariable] int $id): array {
        return ['h' => 'v1', 'id' => $id];
    }

    #[GetMapping(path: '/orders/{id}', version: '2.0+')]
    public function v2(#[PathVariable] int $id, ApiVersion $version, HttpRequest $req): array {
        $attr = $req->getAttribute(DispatcherServlet::ATTR_API_VERSION);
        return ['h' => 'v2', 'v' => (string)$version, 'attr' => (string)$attr];
    }

    #[GetMapping(path: '/health')]
    public function health(?ApiVersion $version): array {
        return ['h' => 'health', 'v' => $version === null ? null : (string)$version];
    }

    #[GetMapping(path: '/mixed')]
    public function mixedNeutral(?ApiVersion $version): array {
        return ['h' => 'neutral', 'v' => $version === null ? null : (string)$version];
    }

    #[GetMapping(path: '/mixed', version: '2.0')]
    public function mixedV2(): array {
        return ['h' => 'mixed-v2'];
    }

    #[GetMapping(path: '/fixed', version: '1.1')]
    public function fixed11(): array {
        return ['h' => 'fixed'];
    }

    #[GetMapping(path: '/fixed', version: '1.1+')]
    public function base11(): array {
        return ['h' => 'baseline'];
    }

    #[GetMapping(path: '/only2', version: '2.0')]
    public function only2(): array {
        return ['h' => 'only2'];
    }

    #[GetMapping(path: '/items/{id}', version: '1.0')]
    public function itemV1(#[PathVariable] int $id): array {
        return ['h' => 'item'];
    }

    #[GetMapping(path: '/resp', version: '1.0+')]
    public function resp(): ResponseEntity {
        $r = new ResponseEntity();
        $r->getHeaders()->set('Vary', 'Accept');
        $r->getHeaders()->add('Link', '<https://app.example.com/p2>; rel="next"');
        $r->setBody(['h' => 'resp']);
        return $r;
    }
}

#[RestController]
class AvpController {
    #[GetMapping(path: '/avp/orders/{id}', version: '2+')]
    public function v2(#[PathVariable] int $id, HttpRequest $req, ApiVersion $version): array {
        return [
            'h' => 'v2',
            'v' => (string)$version,
            'routing' => $req->getAttribute(DispatcherServlet::ATTR_ROUTING_PATH),
            'uri' => $req->getUri(),
        ];
    }

    #[GetMapping(path: '/avp/health')]
    public function health(): array {
        return ['h' => 'health'];
    }

    #[GetMapping(path: '/{tenant}/avp-t')]
    public function tenant(#[PathVariable] string $tenant): array {
        return ['h' => 'tenant', 'tenant' => $tenant];
    }

    #[GetMapping(path: '/avp-t', version: '1+')]
    public function tV1(): array {
        return ['h' => 'avp-t-v1'];
    }
}

/** A request that is not an InternalHttpRequest (as a Swoole request is not). */
final class AvPlainRequest extends HttpRequest {
    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct(string $method, string $uri, array $headers = []) {
        $this->headers = new HttpHeaders();
        foreach ($headers as $k => $v) {
            $this->headers->add($k, $v);
        }
        $this->body = '';
        $this->contentType = '';
        $this->method = $method;
        $this->uri = $uri;
        $this->queryParams = [];
        $this->postParams = [];
        $this->cookies = [];
        $this->files = [];
    }

    public function exitsAfterResponse(): bool {
        return false;
    }
}

/** Doc 10: API versions in the dispatcher (header, query and path strategies). */
#[RestController]
class AvcorsController {
    #[GetMapping(path: '/avc/doc', version: '1.0')]
    #[\dev\winterframework\stereotype\web\CrossOrigin(origins: ['https://one.example.com'])]
    public function v1(): array {
        return ['h' => 'v1'];
    }

    #[GetMapping(path: '/avc/doc', version: '2.0')]
    #[\dev\winterframework\stereotype\web\CrossOrigin(origins: ['https://two.example.com'])]
    public function v2(): array {
        return ['h' => 'v2'];
    }
}

final class DispatcherApiVersionTest extends TestCase {

    private const HEADER = [
        'winter.web.apiVersion.use.header' => 'API-Version',
        'winter.web.apiVersion.supportedVersions' => ['1.0', '1.1', '2.0'],
        'winter.web.apiVersion.deprecations' => [[
            'version' => '1.0',
            'deprecated' => '2026-06-30T00:00:00Z',
            'sunset' => '2027-01-31T00:00:00Z',
            'link' => 'https://developer.example.com/v2',
        ]],
    ];

    private function harness(array $config = self::HEADER, array $props = [], bool $problems = true, array $controllers = [AvdController::class]): DispatcherHarness {
        $reg = (new \ReflectionClass(WinterRequestMappingRegistry::class))->newInstanceWithoutConstructor();
        $reg->useApiVersioning(ApiVersioning::fromProperties(new McpTestProps($config), [new ApiVersion(2)]));
        $ctl = $problems
            ? new ProblemDetailErrorController(new DefaultResponseRenderer(), new ProblemDetailsConfig(true, 'https://errors.example.com/'))
            : null;
        return new DispatcherHarness($controllers, $props + $config, [], $ctl, null, [], \dev\winterframework\io\metrics\prometheus\NoAdapter::class, $reg);
    }

    private function path(): DispatcherHarness {
        return $this->harness([
            'winter.web.apiVersion.use.path' => 0,
            'winter.web.apiVersion.supportedVersions' => ['1', '2'],
        ], [], true, [AvpController::class]);
    }

    /** @return array{0: int, 1: mixed, 2: ResponseEntity} */
    private static function send(DispatcherHarness $h, HttpRequest $req): array {
        $res = new ResponseEntity();
        $res->setOutputStream(new BufferedHttpOutputStream());
        $h->dispatcher->dispatch($req, $res);
        return [$res->getStatus()->getValue(), json_decode($res->getOutputStream()->getContents(), true), $res];
    }

    public function testFixedBaselineAndInjectedVersion(): void {
        $h = $this->harness();
        foreach (['1.0' => 'v1', '1.1' => 'v1', 'v1.1' => 'v1', '2' => 'v2', '2.0.0' => 'v2'] as $v => $handler) {
            [$status, $body] = $h->call('GET', '/avd/orders/7', [], null, ['API-Version' => (string)$v]);
            $this->assertSame(200, $status, (string)$v);
            $this->assertSame($handler, $body['h'], (string)$v);
        }
        [, $body] = $h->call('GET', '/avd/orders/7', [], null, ['API-Version' => '2']);
        $this->assertSame('2.0.0', $body['v']);
        $this->assertSame('2.0.0', $body['attr']);
        [, $body] = $h->call('GET', '/avd/fixed', [], null, ['API-Version' => '1.1']);
        $this->assertSame('fixed', $body['h'], 'fixed beats baseline at its exact version');
        [, $body] = $h->call('GET', '/avd/fixed', [], null, ['API-Version' => '2']);
        $this->assertSame('baseline', $body['h']);
    }

    public function testUnsupportedAndInvalidVersions400WithoutEcho(): void {
        $h = $this->harness();
        foreach (['3.0' => 'Unsupported API version', 'abc<script>' => 'Invalid API version', '1.2.3.4' => 'Invalid API version'] as $v => $msg) {
            [$status, $body, $res, $raw] = $h->call('GET', '/avd/orders/7', [], null, ['API-Version' => $v]);
            $this->assertSame(400, $status, $v);
            $this->assertSame($msg, $body['detail'], $v);
            $this->assertFalse(str_contains($raw, 'script') || str_contains($raw, '1.2.3.4'), 'never echoed');
            $this->assertSame('API-Version', $res->getHeaders()->getFirst('Vary'), 'Vary on errors too');
        }
    }

    public function testMissingVersionAndDefault(): void {
        [$status, $body] = $this->harness()->call('GET', '/avd/orders/7');
        $this->assertSame(400, $status);
        $this->assertSame('API version is required', $body['detail']);
        [$status, $body] = $this->harness()->call('GET', '/avd/mixed');
        $this->assertSame(200, $status, 'a neutral mapping serves a request without a version');
        $this->assertSame(['h' => 'neutral', 'v' => null], $body);

        $withDefault = $this->harness(self::HEADER + ['winter.web.apiVersion.defaultVersion' => '1.1']);
        [$status, $body] = $withDefault->call('GET', '/avd/orders/7');
        $this->assertSame(200, $status);
        $this->assertSame('v1', $body['h']);
    }

    public function testNeutralFallbackAndNotAcceptable(): void {
        $h = $this->harness();
        [, $body] = $h->call('GET', '/avd/mixed', [], null, ['API-Version' => '1.1']);
        $this->assertSame(['h' => 'neutral', 'v' => '1.1.0'], $body);
        [, $body] = $h->call('GET', '/avd/mixed', [], null, ['API-Version' => '2']);
        $this->assertSame('mixed-v2', $body['h']);

        [$status, $body, $res] = $h->call('GET', '/avd/only2', [], null, ['API-Version' => '1.0']);
        $this->assertSame(400, $status);
        $this->assertSame('API version not available for this endpoint', $body['detail']);
        $this->assertSame('@1782777600', $res->getHeaders()->getFirst('Deprecation'), 'a deprecated version keeps its headers on a 400');
        [, , $res] = $h->call('GET', '/avd/only2', [], null, ['API-Version' => '9']);
        $this->assertNull($res->getHeaders()->getFirst('Deprecation'));
    }

    public function testVersionIgnoredOnNeutralOnlyPathAndUnknownPath404(): void {
        $h = $this->harness();
        [$status, $body, $res] = $h->call('GET', '/avd/health', [], null, ['API-Version' => 'latest']);
        $this->assertSame(200, $status);
        $this->assertSame(['h' => 'health', 'v' => null], $body);
        $this->assertNull($res->getHeaders()->getFirst('Vary'));
        [$status] = $h->call('GET', '/avd/nothing/here', [], null, ['API-Version' => 'junk']);
        $this->assertSame(404, $status);
    }

    public function testQueryStrategy(): void {
        $h = $this->harness(['winter.web.apiVersion.use.query' => 'version', 'winter.web.apiVersion.supportedVersions' => ['1']]);
        [, $body, $res] = $h->call('GET', '/avd/orders/7', ['version' => '2']);
        $this->assertSame('v2', $body['h']);
        $this->assertNull($res->getHeaders()->getFirst('Vary'), 'the version is in the URL');
        [$status] = $h->call('GET', '/avd/orders/7', ['version' => ['1', '2']]);
        $this->assertSame(400, $status, 'an array value is invalid');
        [$status] = $h->call('GET', '/avd/health', ['version' => 'latest']);
        $this->assertSame(200, $status);
    }

    public function testDeprecationHeadersReappliedAfterMerge(): void {
        $h = $this->harness();
        [$status, , $res] = $h->call('GET', '/avd/resp', [], null, ['API-Version' => '1.0']);
        $this->assertSame(200, $status);
        $hd = $res->getHeaders();
        $this->assertSame('@1782777600', $hd->getFirst('Deprecation'));
        $this->assertSame('Sun, 31 Jan 2027 00:00:00 GMT', $hd->getFirst('Sunset'));
        $this->assertSame([
            '<https://app.example.com/p2>; rel="next"',
            '<https://developer.example.com/v2>; rel="deprecation"; type="text/html"',
        ], $hd->get('Link'));
        $this->assertSame('Accept, API-Version', $hd->getFirst('Vary'));
        [, , $res] = $h->call('GET', '/avd/resp', [], null, ['API-Version' => '2']);
        $this->assertNull($res->getHeaders()->getFirst('Deprecation'));
    }

    public function testDeprecatedHeadersExposedForCors(): void {
        $h = $this->harness(self::HEADER, [
            'winter.web.cors.allowedOrigins' => ['https://app.example.com'],
            'winter.web.cors.allowedHeaders' => ['Content-Type', 'API-Version'],
        ]);
        [, , $res] = $h->call('GET', '/avd/orders/7', [], null, ['API-Version' => '1.0', 'Origin' => 'https://app.example.com']);
        $this->assertSame('Deprecation, Sunset, Link', $res->getHeaders()->getFirst('Access-Control-Expose-Headers'));
        $vary = array_map('trim', explode(',', (string)$res->getHeaders()->getFirst('Vary')));
        sort($vary);
        $this->assertSame(['API-Version', 'Origin'], $vary);
    }

    public function testPreflightUsesTheVersionsCrossOrigin(): void {
        // The query strategy carries the version on the preflight too: its own #[CrossOrigin] applies.
        $h = $this->harness(['winter.web.apiVersion.use.query' => 'version', 'winter.web.apiVersion.supportedVersions' => ['1.0', '2.0'],
            'winter.web.apiVersion.defaultVersion' => '1.0'], [], true, [AvcorsController::class]);
        foreach (['2.0' => 'https://two.example.com', '1.0' => 'https://one.example.com'] as $v => $origin) {
            [$status, , $res] = $h->call('OPTIONS', '/avc/doc', ['version' => $v], null,
                ['Origin' => $origin, 'Access-Control-Request-Method' => 'GET']);
            $this->assertSame($origin, $res->getHeaders()->getFirst('Access-Control-Allow-Origin'), $v . ' status ' . $status);
        }
        // Without a version (the header strategy's preflight never has one): the default version's variant.
        [, , $res] = $h->call('OPTIONS', '/avc/doc', [], null,
            ['Origin' => 'https://one.example.com', 'Access-Control-Request-Method' => 'GET']);
        $this->assertSame('https://one.example.com', $res->getHeaders()->getFirst('Access-Control-Allow-Origin'));
    }

    public function testProblemSlugsCarryApiverCodes(): void {
        $h = $this->harness(self::HEADER, [], true);
        [$status, $body] = $h->call('GET', '/avd/orders/7', [], null, ['API-Version' => '3']);
        $this->assertSame(400, $status);
        $this->assertSame('Unsupported API version', $body['title']);
        $this->assertSame('https://errors.example.com/api-version-unsupported', $body['type']);
        $this->assertSame(['1.0.0', '1.1.0', '2.0.0'], $body['supportedVersions']);
        foreach ([['x', 'api-version-invalid'], [null, 'api-version-missing']] as [$v, $slug]) {
            [, $body] = $h->call('GET', '/avd/orders/7', [], null, $v === null ? [] : ['API-Version' => $v]);
            $this->assertSame('https://errors.example.com/' . $slug, $body['type']);
        }
        [, $body] = $h->call('GET', '/avd/only2', [], null, ['API-Version' => '1.1']);
        $this->assertSame('https://errors.example.com/api-version-not-acceptable', $body['type']);
        // Legacy error body: the status text, never the request's value.
        [$status, $body, , $raw] = $this->harness(self::HEADER, [], false)->call('GET', '/avd/orders/7', [], null, ['API-Version' => '3']);
        $this->assertSame(400, $status);
        $this->assertSame('Bad Request', $body['message']);
    }

    public function testStrict405UsesResolvedVersion(): void {
        $h = $this->harness(self::HEADER, ['winter.web.strictStatusCodes' => true]);
        [$status, , $res] = $h->call('DELETE', '/avd/items/5', [], null, ['API-Version' => '1.0']);
        $this->assertSame(405, $status);
        $this->assertSame('GET', $res->getHeaders()->getFirst('Allow'));
        [$status] = $h->call('DELETE', '/avd/items/5', [], null, ['API-Version' => '2']);
        $this->assertSame(404, $status, 'GET exists only in v1');
        [$status] = $h->call('DELETE', '/avd/items/5', [], null, ['API-Version' => 'junk']);
        $this->assertSame(404, $status, 'an invalid version counts as none');
    }

    public function testNegativeVersionedCandidateNotCached(): void {
        $h = $this->harness();
        $cache = new \ReflectionProperty(WinterRequestMappingRegistry::class, 'cachedPaths');
        $h->call('GET', '/avd/orders/1', [], null, ['API-Version' => '1.0']);
        $before = $cache->getValue();
        for ($i = 0; $i < 20; $i++) {
            $h->call('GET', '/avd/nope-' . $i, [], null, ['API-Version' => (string)$i]);
            $h->call('GET', '/avd/orders/1', [], null, ['API-Version' => 'bad' . $i]);
            $h->call('GET', '/avd/orders/1', [], null, ['API-Version' => '9.' . $i]);
        }
        $this->assertSame(count($before), count($cache->getValue()), 'misses never add a path');
        $this->assertSame(array_keys($before['avd/orders/1']), array_keys($cache->getValue()['avd/orders/1']),
            'invalid and unsupported versions add no key');
    }

    public function testPathStrategyStripsOnlyForVersionedRoutes(): void {
        $h = $this->path();
        [$status, $body] = $h->call('GET', '/v2/avp/orders/7');
        $this->assertSame(200, $status);
        $this->assertSame(['h' => 'v2', 'v' => '2.0.0', 'routing' => '/avp/orders/7', 'uri' => '/v2/avp/orders/7'], $body);
        [$status] = $h->call('GET', '/v2/avp/health');
        $this->assertSame(404, $status, 'no /vN/ alias for a neutral route');
        [$status] = $h->call('GET', '/v1/mcp');
        $this->assertSame(404, $status);
        [$status] = $h->call('GET', '/avp/health');
        $this->assertSame(200, $status);
        [$status, $body] = $h->call('GET', '/v9/avp/orders/7');
        $this->assertSame(400, $status);
        $this->assertSame('Unsupported API version', $body['detail']);
        [$status, $body] = $h->call('GET', '/avp/orders/7');
        $this->assertSame(400, $status);
        $this->assertSame('API version is required', $body['detail']);
    }

    public function testPathStrategyAfterContextPath(): void {
        $h = $this->harness([
            'winter.web.apiVersion.use.path' => 0,
            'winter.web.apiVersion.supportedVersions' => ['1', '2'],
        ], ['server.context-path' => '/api'], true, [AvpController::class]);
        [$status, $body] = $h->call('GET', '/api/v2/avp/orders/7');
        $this->assertSame(200, $status);
        $this->assertSame(['h' => 'v2', 'v' => '2.0.0', 'routing' => '/avp/orders/7', 'uri' => '/api/v2/avp/orders/7'], $body);
        [$status] = $h->call('GET', '/api/v2/avp/health');
        $this->assertSame(404, $status);
    }

    public function testUnstrippedPlaceholderMatchWins(): void {
        $h = $this->path();
        [$status, $body] = $h->call('GET', '/v2/avp-t');
        $this->assertSame(200, $status);
        $this->assertSame(['h' => 'tenant', 'tenant' => 'v2'], $body);
    }

    public function testMcpMappingIdSelectsExactVariant(): void {
        $h = $this->harness();
        $inner = function (string $uri, string $id, string $callerVersion) {
            $hd = new HttpHeaders();
            $hd->add('API-Version', $callerVersion);
            $r = new InternalHttpRequest(new McpStubRequest(), 'GET', $uri, [], [], '', '', $hd);
            $r->setAttribute(DispatcherServlet::ATTR_INTERNAL_MAPPING_ID, $id);
            return $r;
        };
        [, $body] = self::send($h, $inner('/avd/orders/7', AvdController::class . '::v2()', '1.0'));
        $this->assertSame('v2', $body['h'], 'the tool runs its own mapping, not the caller version');
        $this->assertSame('2.0.0', $body['v']);
        [, $body] = self::send($h, $inner('/avd/fixed', AvdController::class . '::base11()', '1.1'));
        $this->assertSame('baseline', $body['h']);
        [, $body] = self::send($h, $inner('/avd/mixed', AvdController::class . '::mixedNeutral()', '2.0'));
        $this->assertSame(['h' => 'neutral', 'v' => null], $body);

        // Only an InternalHttpRequest is trusted with the attribute.
        $plain = new AvPlainRequest('GET', '/avd/orders/7', ['API-Version' => '1.0']);
        $plain->setAttribute(DispatcherServlet::ATTR_INTERNAL_MAPPING_ID, AvdController::class . '::v2()');
        [, $body] = self::send($h, $plain);
        $this->assertSame('v1', $body['h']);
    }
}
