<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/**
 * Doc 07 §6.1: #[RateLimited] through a real boot (scan, registry, local
 * Swoole\Table, dispatcher) of the ratelimitapp fixture, in a subprocess.
 */
final class RateLimitGuardTest extends TestCase {
    private const APP = 'winterBootTests\\fixtures\\ratelimitapp\\RateLimitApp';
    private const LOCAL = "    resilience:\n        ratelimit:\n            store: local\n";

    private static function get(string $uri, array $headers = [], string $ip = '10.0.0.1'): array {
        return ['method' => 'GET', 'uri' => $uri, 'headers' => $headers, 'ip' => $ip];
    }

    public function test429WithRetryAfterAndHeaders(): void {
        [$a, $b, $c] = AppBoot::run(self::APP, self::LOCAL, [self::get('/rl/ping'), self::get('/rl/ping'), self::get('/rl/ping')]);
        $this->assertSame(200, $a['status']);
        $this->assertSame('"default";q=2;w=60', $a['headers']['RateLimit-Policy'] ?? null, 'no class name in headers');
        $this->assertTrue(str_starts_with($a['headers']['RateLimit'] ?? '', '"default";r=1;t='), json_encode($a));
        $this->assertSame(200, $b['status'], 'the aspect does not count a controller call twice');
        $this->assertSame(429, $c['status']);
        $this->assertTrue((int)($c['headers']['Retry-After'] ?? 0) >= 1, json_encode($c));
        $this->assertTrue(str_starts_with($c['headers']['RateLimit'] ?? '', '"default";r=0;'), json_encode($c));
        $this->assertSame('Too many requests', $c['body']['error'] ?? null, json_encode($c['body']));
        $this->assertFalse(str_contains(json_encode($c), 'RateController'), 'no limiter internals in the response');
    }

    public function testOtherClientsHaveTheirOwnBudget(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [self::get('/rl/ping'), self::get('/rl/ping'), self::get('/rl/ping', [], '10.0.0.2')]);
        $this->assertSame(200, $r[2]['status']);
    }

    public function testLimitRunsBeforeBodyParsing(): void {
        $bad = ['method' => 'POST', 'uri' => '/rl/body', 'body' => '{not json', 'ip' => '10.0.0.1'];
        [$a, $b] = AppBoot::run(self::APP, self::LOCAL, [$bad, $bad]);
        $this->assertSame(400, $a['status'], json_encode($a));
        $this->assertSame(429, $b['status'], 'counted before the body was parsed');
    }

    public function testPrincipalKeyFromPreHandle(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/rl/principal', ['X-Auth' => 'alice']),
            self::get('/rl/principal', ['X-Auth' => 'alice'], '10.0.0.9'),
            self::get('/rl/principal', ['X-Auth' => 'bob']),
        ]);
        $this->assertSame([200, 429, 200], array_column($r, 'status'), 'per principal, whatever the IP');
    }

    public function testAfterCompletionRunsOn429(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [self::get('/rl/ping'), self::get('/rl/ping'), self::get('/rl/ping')]);
        $this->assertSame(['preHandle', 'afterCompletion'], $r[2]['events']);
    }

    public function testRefusedRequestIsNotChargedToLaterLimits(): void {
        // two-ip: 1 per IP; two-user: 2 per X-User. The 2nd call is refused by the IP limit
        // only; if it were charged to the user, the 3rd call (another IP) would be refused.
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/rl/two', ['X-User' => 'u1'], '10.0.0.1'),
            self::get('/rl/two', ['X-User' => 'u1'], '10.0.0.1'),
            self::get('/rl/two', ['X-User' => 'u1'], '10.0.0.2'),
            self::get('/rl/two', ['X-User' => 'u1'], '10.0.0.3'),
        ]);
        $this->assertSame([200, 429, 200, 429], array_column($r, 'status'), json_encode($r));
        $this->assertSame('"two-ip";q=1;w=60, "two-user";q=2;w=60', $r[0]['headers']['RateLimit-Policy'] ?? null);
    }

    public function testServiceMethodLimitedByArgument(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/rl/tenant?t=a'), self::get('/rl/tenant?t=a'), self::get('/rl/tenant?t=b'),
        ]);
        $this->assertSame([200, 429, 200], array_column($r, 'status'), json_encode($r));
        $this->assertSame(['export' => 'exported b', 'count' => 1], $r[2]['body']);
        $this->assertTrue((int)($r[1]['headers']['Retry-After'] ?? 0) >= 1, 'the aspect\'s 429 carries Retry-After');
        $this->assertFalse(isset($r[1]['headers']['RateLimit']), 'service limits add no RateLimit headers');
    }

    public function testProblemDetailsFormat(): void {
        $yml = self::LOCAL . "    web:\n        problemdetails:\n            enabled: true\n";
        $r = AppBoot::run(self::APP, $yml, [self::get('/rl/ping'), self::get('/rl/ping'), self::get('/rl/ping')]);
        $this->assertSame(429, $r[2]['status']);
        $this->assertSame('application/problem+json', $r[2]['headers']['Content-Type'] ?? null);
        $this->assertSame(['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429,
            'detail' => 'Too many requests', 'instance' => '/rl/ping', 'code' => 'WINTER-RATE-0001'], $r[2]['body']);
        $this->assertTrue(isset($r[2]['headers']['Retry-After']));
    }

    public function testGlobalLimitCountsUnmatchedAndExemptsActuatorAndExcludes(): void {
        $yml = "    resilience:\n        ratelimit:\n            store: local\n            global:\n"
            . "                enabled: true\n                limit: 2\n                windowSeconds: 60\n"
            . "                exclude: [ '^rl/free' ]\n"
            . "management:\n    endpoints:\n        enabled: true\n    endpoint:\n        health:\n"
            . "            enabled: true\n            path: probes/live\n";
        $r = AppBoot::run(self::APP, $yml, [
            self::get('/nope'), self::get('/nope'), self::get('/nope'),
            self::get('/probes/live'), self::get('/probes/live'), self::get('/probes/live'),
            self::get('/rl/free'), self::get('/rl/free'), self::get('/rl/free'),
            self::get('/nope', [], '10.0.0.2'),
        ]);
        $this->assertSame([404, 404, 429], array_column(array_slice($r, 0, 3), 'status'), 'unmatched URIs are counted');
        $this->assertSame([200, 200, 200], array_column(array_slice($r, 3, 3), 'status'), 'actuator at a custom path is exempt');
        $this->assertSame([200, 200, 200], array_column(array_slice($r, 6, 3), 'status'), 'exclude on the routing path');
        $this->assertSame(404, $r[9]['status']);
        $this->assertSame(['afterCompletion'], $r[2]['events'], 'a global 429 comes before preHandle, like a 404');
    }

    public function testMissingStoreStopsStartup(): void {
        $f = AppBoot::failure(self::APP, '');
        $this->assertSame('WINTER-RATE-0007', $f['code'], $f['message']);
        $this->assertTrue(str_contains($f['message'], 'choose winter.resilience.ratelimit.store: local (this pod only), redis'),
            $f['message']);
    }

    public function testRedisStoreWithoutModuleStopsStartup(): void {
        $f = AppBoot::failure(self::APP, "    resilience:\n        ratelimit:\n            store: redis\n");
        $this->assertSame('WINTER-RATE-0007', $f['code'], $f['message']);
        $this->assertTrue(str_contains($f['message'], 'winter-data-redis'), $f['message']);
    }

    public function testTokenBucketOnLocalStopsStartup(): void {
        $yml = self::LOCAL . "            limits:\n                body:\n                    algorithm: TOKEN_BUCKET\n";
        $f = AppBoot::failure(self::APP, $yml);
        $this->assertSame('WINTER-RATE-0006', $f['code'], $f['message']);
        $this->assertTrue(str_contains($f['message'], 'TOKEN_BUCKET needs store redis'), $f['message']);
    }

    public function testYmlOverridesTheAttributeLimit(): void {
        $yml = self::LOCAL . "            limits:\n                body:\n                    limit: 3\n";
        $bad = ['method' => 'POST', 'uri' => '/rl/body', 'body' => '{"name":"x"}', 'ip' => '10.0.0.1'];
        $r = AppBoot::run(self::APP, $yml, [$bad, $bad, $bad, $bad]);
        $this->assertSame([200, 200, 200, 429], array_column($r, 'status'), json_encode($r));
    }

    public function testBadTrustedProxyStopsStartup(): void {
        $f = AppBoot::failure(self::APP, self::LOCAL . "    web:\n        trustedProxies: [ '10.0.0.0/99' ]\n");
        $this->assertSame('WINTER-RATE-0010', $f['code'], $f['message']);
    }

    public function testTrustedProxyForwardsTheClientIp(): void {
        $yml = self::LOCAL . "    web:\n        trustedProxies: [ 10.0.0.0/8 ]\n";
        $r = AppBoot::run(self::APP, $yml, [
            self::get('/rl/ping', ['X-Forwarded-For' => '203.0.113.7'], '10.1.1.1'),
            self::get('/rl/ping', ['X-Forwarded-For' => '203.0.113.7'], '10.2.2.2'),
            self::get('/rl/ping', ['X-Forwarded-For' => '203.0.113.7'], '10.3.3.3'),
            self::get('/rl/ping', ['X-Forwarded-For' => '203.0.113.8'], '10.3.3.3'),
        ]);
        $this->assertSame([200, 200, 429, 200], array_column($r, 'status'), 'one client behind several proxies');
    }

    public function testInheritedLimits(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/rl/svc-quota'), self::get('/rl/svc-quota'), self::get('/rl/svc-quota'),
        ]);
        $this->assertSame([200, 200, 429], array_column($r, 'status'),
            'a service inheriting a limited method finds its limit (named after the declaring class): ' . json_encode($r));
    }

    public function testRepeatedLimitsOnAServiceMethod(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/rl/pair?who=a'), self::get('/rl/pair?who=a'), self::get('/rl/pair?who=b'),
            self::get('/rl/pair?who=c'), self::get('/rl/pair?who=d'),
        ]);
        // pair-a (3 in all) is checked first, then pair-b (1 per who). Calls 1-3 each use pair-a;
        // call 2 is then refused by pair-b. Calls 4-5 are refused by the full pair-a: both limits apply.
        $this->assertSame([200, 429, 200, 429, 429], array_column($r, 'status'), json_encode($r));
    }

    public function testHeadersSurviveAResponseEntity(): void {
        [$a] = AppBoot::run(self::APP, self::LOCAL, [self::get('/rl/entity')]);
        $this->assertSame(200, $a['status']);
        $this->assertSame('"entity";q=5;w=60', $a['headers']['RateLimit-Policy'] ?? null, json_encode($a));
    }

    public function testMcpToolCallCountsOnceAndSkipsTheGlobalLimit(): void {
        $yml = self::LOCAL . "            global:\n                enabled: true\n                limit: 3\n"
            . "                windowSeconds: 60\n";
        $mcp = ['method' => 'POST', 'uri' => '/mcp', 'ip' => '10.0.0.1',
            'headers' => ['Accept' => 'application/json, text/event-stream'],
            'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'entity_tool', 'arguments' => new \stdClass()]])];
        $r = AppBoot::run(self::APP, $yml, [$mcp, $mcp, self::get('/rl/entity'), self::get('/rl/entity')]);
        $this->assertSame(200, $r[0]['status'], json_encode($r[0]));
        $this->assertFalse($r[0]['body']['result']['isError'] ?? true, json_encode($r[0]['body']));
        // global (3): mcp, mcp, entity -> the 4th request is refused by the global limit, which proves
        // the inner dispatches were not counted against it (they would have filled it after 2 calls).
        $this->assertSame([200, 429], array_column(array_slice($r, 2), 'status'), json_encode($r));
        $this->assertTrue(str_contains($r[3]['headers']['RateLimit-Policy'] ?? '', '"global"'), json_encode($r[3]));
        // entity limit 5: 2 inner + 1 direct = 3 used, so the direct call showed 2 left (counted once each).
        $this->assertTrue(str_starts_with($r[2]['headers']['RateLimit'] ?? '', '"entity";r=2;'), json_encode($r[2]));
    }

    public function testExcludeMatchesBehindAContextPath(): void {
        $yml = "    resilience:\n        ratelimit:\n            store: local\n            global:\n"
            . "                enabled: true\n                limit: 1\n                windowSeconds: 60\n"
            . "                exclude: [ '^rl/free' ]\n";
        $r = AppBoot::run(self::APP, $yml, [self::get('/rl/free'), self::get('/rl/free'), self::get('/rl/free')]);
        $this->assertSame([200, 200, 200], array_column($r, 'status'));
    }

    private const SHED_YML = "    resilience:\n        ratelimit:\n            store: local\n        shedding:\n"
        . "            enabled: true\n            exclude: [ '^rl/free' ]\n"
        . "management:\n    endpoints:\n        enabled: true\n    endpoint:\n        health:\n"
        . "            enabled: true\n            path: probes/live\n";

    public function testShedRequestAnswers503BeforeInterceptors(): void {
        $r = AppBoot::run(self::APP, self::SHED_YML, [
            self::get('/rl/ping'), ['primeShedding' => 5],
            self::get('/rl/ping'), self::get('/nope'), self::get('/probes/live'), self::get('/rl/free'),
        ], "    swoole:\n        hook_flags: SWOOLE_HOOK_ALL\n");
        $this->assertSame(200, $r[0]['status'], 'not shed before the worker is overloaded');
        $this->assertSame(503, $r[1]['status'], json_encode($r[1]));
        $this->assertSame('1', $r[1]['headers']['Retry-After'] ?? null);
        $this->assertSame('Service temporarily unavailable', $r[1]['body']['error'] ?? null, json_encode($r[1]['body']));
        $this->assertSame(['afterCompletion'], $r[1]['events'], 'shed before preHandle, like a 404');
        $this->assertSame(503, $r[2]['status'], 'unmatched URIs are shed too');
        $this->assertSame(200, $r[3]['status'], 'actuator at a custom path is never shed');
        $this->assertSame(200, $r[4]['status'], 'exclude on the routing path');
    }

    public function testSheddingNeedsHookFlagsAtStartup(): void {
        $f = AppBoot::failure(self::APP, self::SHED_YML);
        $this->assertSame('WINTER-RATE-0011', $f['code'], $f['message']);
    }
}
