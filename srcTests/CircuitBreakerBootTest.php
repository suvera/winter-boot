<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/**
 * Doc 07 §6.5 through a booted app and the native AOP: the 503 answer, the
 * fallback, retry outside the breaker and the startup checks.
 */
final class CircuitBreakerBootTest extends TestCase {
    private const APP = 'winterBootTests\\fixtures\\breakerapp\\BreakerApp';
    private const LOCAL = "    resilience:\n        circuitbreaker:\n            store: local\n";

    private static function get(string $uri): array {
        return ['method' => 'GET', 'uri' => $uri, 'headers' => [], 'ip' => '10.0.0.1'];
    }

    public function testOpenBreakerAnswers503WithRetryAfter(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/cb/charge?fail=1'), self::get('/cb/charge?fail=1'),
            self::get('/cb/charge?fail=0'), self::get('/cb/refund'), self::get('/cb/state'),
        ]);
        $this->assertSame([500, 500, 503, 503, 200], array_column($r, 'status'), json_encode($r));
        $this->assertSame('30', $r[2]['headers']['Retry-After'] ?? null, json_encode($r[2]));
        $this->assertSame('Service temporarily unavailable', $r[2]['body']['error'] ?? null, json_encode($r[2]['body']));
        $this->assertFalse(str_contains(json_encode($r[2]), 'pay'), 'the breaker name stays out of the response');
        $this->assertSame('OPEN', $r[4]['body']['pay'], 'refund shares the pay breaker');
    }

    public function testFallbackOnFailureAndWhenOpen(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [
            self::get('/cb/quote?fail=1'), self::get('/cb/quote?fail=1'), self::get('/cb/quote?fail=0'),
        ]);
        $this->assertSame([200, 200, 200], array_column($r, 'status'), json_encode($r));
        $this->assertSame('cached EUR after RuntimeException', $r[0]['body']['r'], 'default argument filled in');
        $this->assertSame('cached EUR after CallNotPermittedException', $r[2]['body']['r']);
    }

    public function testFallbackOnlyForItsExceptionType(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [self::get('/cb/stock?fail=1'), self::get('/cb/stock?fail=0')]);
        $this->assertSame('error: stock down', $r[0]['body']['r'], 'a RuntimeException is not its type');
        $this->assertSame('unknown', $r[1]['body']['r'], 'open: CallNotPermittedException is');
    }

    public function testRetryOutsideBreakerKeepsRetryingAndDoesNotRetryNotPermitted(): void {
        $r = AppBoot::run(self::APP, self::LOCAL, [self::get('/cb/retried?fail=1'), self::get('/cb/retried?fail=1')]);
        $this->assertSame('error: down', $r[0]['body']['r'], 'the breaker fallback did not end the retries');
        $this->assertSame(3, $r[0]['body']['attempts'], 'three attempts, each through the breaker');
        $this->assertSame('breaker fallback for CallNotPermittedException', $r[1]['body']['r']);
        $this->assertSame(3, $r[1]['body']['attempts'], 'open: not retried, the body never ran');
    }

    public function testFallbackRunsWhenTheRetryIsSwitchedOff(): void {
        $yml = "    resilience:\n        retry:\n            enabled: false\n        circuitbreaker:\n            store: local\n";
        [$r] = AppBoot::run(self::APP, $yml, [self::get('/cb/retried?fail=1')]);
        $this->assertSame('breaker fallback for RuntimeException', $r['body']['r'], 'no retry runs, so the fallback does');
        $this->assertSame(1, $r['body']['attempts']);
    }

    public function testStoreIsRequired(): void {
        $f = AppBoot::failure(self::APP, '');
        $this->assertSame('WINTER-RATE-0007', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'store: local'), $f['message']);
    }

    public function testRedisStoreNotAvailableYet(): void {
        $f = AppBoot::failure(self::APP, "    resilience:\n        circuitbreaker:\n            store: redis\n");
        $this->assertSame('WINTER-RATE-0007', $f['code']);
        $this->assertTrue(str_contains($f['message'], 'not available in this release'), $f['message']);
    }

    public function testYmlOverride(): void {
        $yml = self::LOCAL . "            instances:\n                pay:\n                    minimumCalls: 3\n";
        $r = AppBoot::run(self::APP, $yml, [
            self::get('/cb/charge?fail=1'), self::get('/cb/charge?fail=1'), self::get('/cb/charge?fail=0'),
        ]);
        $this->assertSame([500, 500, 200], array_column($r, 'status'), 'minimumCalls 3 from yml');
    }

    public function testActuatorListsBreakersReadOnly(): void {
        $yml = self::LOCAL . "management:\n    endpoints:\n        enabled: true\n    endpoint:\n"
            . "        circuitbreakers:\n            enabled: true\n";
        $r = AppBoot::run(self::APP, $yml, [
            self::get('/cb/charge?fail=1'), self::get('/cb/charge?fail=1'), self::get('/circuitbreakers'),
            ['method' => 'POST', 'uri' => '/circuitbreakers/pay/reset', 'headers' => [], 'ip' => '10.0.0.1'],
        ]);
        $this->assertSame(200, $r[2]['status'], json_encode($r[2]));
        $pay = $r[2]['body']['pay'] ?? [];
        $this->assertSame(['state' => 'OPEN', 'scope' => 'pod', 'mode' => 'THRESHOLD', 'calls' => 2,
            'failureRate' => 100, 'slowCallRate' => 0, 'failureRateThreshold' => 50, 'minimumCalls' => 2,
            'openSeconds' => 30], $pay, 'the window that opened it stays visible while OPEN');
        $this->assertSame(['pay', 'quote', 'retried', 'stock'], array_keys($r[2]['body']));
        $this->assertTrue(in_array($r[3]['status'], [404, 405], true), 'no write routes: ' . $r[3]['status']);
    }
}
