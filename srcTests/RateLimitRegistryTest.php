<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';
require_once __DIR__ . '/fixtures/ratelimit/RateLimitFixtures.php';

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\resilience\ratelimit\KeySource;
use dev\winterframework\resilience\ratelimit\RateLimitDecision;
use dev\winterframework\resilience\ratelimit\RateLimitExceededException;
use dev\winterframework\resilience\ratelimit\RateLimiterRegistry;
use dev\winterframework\resilience\ratelimit\RateLimitKeyUnavailableException;
use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\type\StringSet;
use dev\winterframework\util\Clock;
use winterBootTests\Fixtures\RateLimit\FakeClusterStore;
use winterBootTests\Fixtures\RateLimit\RateLimitConflictFixture;
use winterBootTests\Fixtures\RateLimit\RateLimitRepeatedUnnamedFixture;
use winterBootTests\Support\TestCase;

/**
 * Doc 07 §6.4/§6.7: the registry's startup checks, the onStoreFailure
 * policies with a throwing distributed store, the deny cache and keys of
 * calls without an HTTP request.
 */
final class RateLimitRegistryTest extends TestCase {

    private static function clock(int $ms): Clock {
        return new class($ms) implements Clock {
            public function __construct(public int $ms) {
            }

            public function nowMs(): int {
                return $this->ms;
            }
        };
    }

    private static function registry(array $props, array $beans = [], ?Clock $clock = null, array $classes = []): RateLimiterRegistry {
        $reg = new RateLimiterRegistry();
        if ($clock !== null) {
            $reg->setClock($clock);
        }
        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = StringSet::ofArray(array_merge(iterator_to_array($scanner->getDefaultStereoTypes()), [RateLimited::class]));
        $res = [];
        foreach ($classes as $c) {
            $res[] = $scanner->scanClass($c, $attrs);
        }
        $reg->configure(ClassResources::ofValues(...$res), new McpTestProps($props));
        $reg->finish(new McpTestCtx([], $beans));
        return $reg;
    }

    private static function fails(callable $fn, RateError $code, string $needle): void {
        try {
            $fn();
        } catch (AnnotationException $e) {
            if ($e->getWinterErrorCode() !== $code || !str_contains($e->getMessage(), $needle)) {
                throw new \winterBootTests\Support\AssertionFailed('wrong failure: ' . $e->getWinterErrorCode()->value
                    . ' ' . $e->getMessage());
            }
            return;
        }
        throw new \winterBootTests\Support\AssertionFailed('nothing thrown');
    }

    public function testNothingDeclaredCreatesNothing(): void {
        $reg = self::registry([]);
        $this->assertFalse($reg->isActive());
        $this->assertSame(null, $reg->getLocalStore(), 'no Swoole\Table without a limiter');
    }

    public function testConflictingSharedNameRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local'], [], null, [RateLimitConflictFixture::class]),
            RateError::INVALID_RATE_LIMIT, 'is declared with different settings');
    }

    public function testRepeatedLimitsNeedNames(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local'], [], null, [RateLimitRepeatedUnnamedFixture::class]),
            RateError::INVALID_RATE_LIMIT, 'need distinct names');
    }

    public function testPrincipalWithoutSourceRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local'], [], null,
            [\winterBootTests\Fixtures\RateLimit\RateLimitPrincipalFixture::class]),
            RateError::INVALID_RATE_LIMIT, 'needs a PrincipalKeySource bean');
    }

    public function testGlobalPrincipalKeyRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local',
            'winter.resilience.ratelimit.global.enabled' => true, 'winter.resilience.ratelimit.global.key' => 'principal']),
            RateError::INVALID_RATE_LIMIT, 'it runs before authentication');
    }

    public function testLimitOnNonRouteControllerMethodRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local'], [], null,
            [\winterBootTests\Fixtures\RateLimit\RateLimitHelperController::class]),
            RateError::INVALID_RATE_LIMIT, 'is not a route is never intercepted');
    }

    public function testArgumentKeyOnControllerRouteRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.store' => 'local'], [], null,
            [\winterBootTests\Fixtures\RateLimit\RateLimitArgumentController::class]),
            RateError::INVALID_RATE_LIMIT, 'key: ARGUMENT is not allowed on a controller');
    }

    public function testUnknownLimitSettingRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.ratelimit.limits.login.limt' => 5]),
            RateError::INVALID_RATE_LIMIT, 'is not a rate limit setting');
    }

    public function testRegisterAfterStartupThrows(): void {
        $reg = self::registry(['winter.resilience.ratelimit.store' => 'local']);
        $reg->register('login', new RateLimitSpec('login', 5, 60));
        $this->assertTrue($reg->get('login')->tryAcquire('alice')->allowed, 'registered at boot, before workers start');
        $reg->freeze();
        self::fails(fn() => $reg->register('late', new RateLimitSpec('late', 5, 60)), RateError::INVALID_RATE_LIMIT, 'after startup');
    }

    public function testRegisteredLimiterTakesYmlOverride(): void {
        $reg = new RateLimiterRegistry();
        $reg->configure(ClassResources::ofValues(), new McpTestProps(['winter.resilience.ratelimit.store' => 'local',
            'winter.resilience.ratelimit.limits.security.login.ip.limit' => 2,
            'winter.resilience.ratelimit.limits.security.login.ip.onStoreFailure' => 'deny']));
        $reg->register('security.login.ip', new RateLimitSpec('security.login.ip', 5, 60), '', 'local');
        $reg->finish(new McpTestCtx());
        $l = $reg->get('security.login.ip');
        $this->assertSame(2, $l->getSpec()->limit);
        $this->assertSame('deny', $l->getPolicy());
        $this->assertTrue($l->tryAcquire('1.1.1.1')->allowed);
        $this->assertTrue($l->tryAcquire('1.1.1.1')->allowed);
        try {
            $l->acquireOrThrow('1.1.1.1');
            $this->assertTrue(false, 'third call allowed');
        } catch (RateLimitExceededException $e) {
            $this->assertSame(429, $e->getStatus()->getValue());
            $this->assertSame('Too many requests', $e->getMessage());
        }
    }

    public function testClusterStoreWarnsWithoutTcpHooks(): void {
        if (!defined('SWOOLE_HOOK_TCP')) {
            return;
        }
        $this->assertTrue(str_contains((string)RateLimiterRegistry::hookWarning(0), 'lacks SWOOLE_HOOK_TCP'));
        $this->assertTrue(RateLimiterRegistry::hookWarning(null) !== null, 'absent means no hooks');
        $this->assertSame(null, RateLimiterRegistry::hookWarning('SWOOLE_HOOK_ALL'));
        $this->assertSame(null, RateLimiterRegistry::hookWarning(['SWOOLE_HOOK_TCP']));
        $this->assertTrue(RateLimiterRegistry::hookWarning(['SWOOLE_HOOK_ALL', '-SWOOLE_HOOK_TCP']) !== null);
        $this->assertSame(null, RateLimiterRegistry::hookWarning((string)SWOOLE_HOOK_ALL), 'a $env number');
    }

    // ------------------------------------------------------------ failure policy

    private static function withFake(string $policy, FakeClusterStore $fake, ?Clock $clock = null): RateLimiterRegistry {
        $reg = new RateLimiterRegistry();
        $reg->setClock($clock ?? self::clock(60000 * 100));
        $reg->configure(ClassResources::ofValues(), new McpTestProps(['winter.resilience.ratelimit.store' => 'fake',
            'winter.resilience.ratelimit.onStoreFailure' => $policy, 'winter.resilience.ratelimit.redis.slowMs' => 50]));
        $reg->register('api', new RateLimitSpec('api', 2, 60));
        $reg->finish(new McpTestCtx([], ['fake' => $fake]));
        return $reg;
    }

    public function testDefaultFallsBackToLocal(): void {
        $fake = new FakeClusterStore();
        $fake->fail = true;
        $reg = self::withFake('local', $fake);
        $l = $reg->get('api');
        $d = $l->tryAcquire('c');
        $this->assertTrue($d->allowed);
        $this->assertSame('fallback-local', $d->source);
        $l->tryAcquire('c');
        $this->assertFalse($l->tryAcquire('c')->allowed, 'still limited, per pod');
    }

    public function testAllowPolicy(): void {
        $fake = new FakeClusterStore();
        $fake->fail = true;
        $l = self::withFake('allow', $fake)->get('api');
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($l->tryAcquire('c')->allowed);
        }
    }

    public function testDenyPolicyAnswers503WithRetryAfter(): void {
        $fake = new FakeClusterStore();
        $fake->fail = true;
        $l = self::withFake('deny', $fake)->get('api');
        try {
            $l->tryAcquire('c');
            $this->assertTrue(false, 'allowed');
        } catch (RateLimitExceededException $e) {
            $this->assertSame(503, $e->getStatus()->getValue());
            $this->assertSame(RateError::RATE_STORE_UNAVAILABLE, $e->getWinterErrorCode());
            $this->assertSame(['Retry-After' => '1'], $e->getResponseHeaders());
            $this->assertSame('Service temporarily unavailable', $e->getMessage());
        }
    }

    public function testStoreMarkedDownSkipsCallsFor1s(): void {
        $clock = self::clock(60000 * 100);
        $fake = new FakeClusterStore();
        $fake->fail = true;
        $l = self::withFake('local', $fake, $clock)->get('api');
        $l->tryAcquire('a');
        $l->tryAcquire('b');
        $this->assertSame(1, $fake->calls, 'the second check did not call the down store');
        $fake->fail = false;
        $clock->ms += 1001;
        $this->assertSame('fake', $l->tryAcquire('c')->source, 'back to the store after 1 s');
    }

    public function testSlowCallMarksStoreDown(): void {
        $clock = self::clock(60000 * 100);
        $fake = new FakeClusterStore();
        $fake->clock = $clock;
        $fake->delayMs = 60;
        $l = self::withFake('local', $fake, $clock)->get('api');
        $this->assertSame('fake', $l->tryAcquire('a')->source, 'the slow answer is still used');
        $this->assertSame('fallback-local', $l->tryAcquire('b')->source, 'the next check skips the slow store');
    }

    public function testDenyCacheShortCircuits(): void {
        $fake = new FakeClusterStore();
        $fake->deny = true;
        $l = self::withFake('local', $fake)->get('api');
        $this->assertSame('fake', $l->tryAcquire('c')->source);
        $d = $l->tryAcquire('c');
        $this->assertSame('deny-cache', $d->source);
        $this->assertFalse($d->allowed);
        $this->assertSame(1, $fake->calls);
        $this->assertSame('fake', $l->tryAcquire('other')->source, 'per key');
    }

    public function testDenyCacheCapped(): void {
        $c = new \dev\winterframework\resilience\ratelimit\DenyCache(3);
        foreach (['a', 'b', 'c', 'd'] as $k) {
            $c->remember($k, 5000);
        }
        $this->assertSame(3, $c->size());
        $this->assertSame(0, $c->deniedFor('a', 1000), 'the oldest went first');
        $this->assertSame(4, $c->deniedFor('d', 1000));
    }

    // ------------------------------------------------------------ keys without a request

    public function testNoRequestKeyErrorsByDefault(): void {
        $reg = self::registry(['winter.resilience.ratelimit.store' => 'local']);
        $a = new RateLimited(name: 'bg', limit: 5, key: KeySource::IP);
        try {
            $reg->keyFor($a, null, [], null, 'bg');
            $this->assertTrue(false, 'a key was invented');
        } catch (RateLimitKeyUnavailableException $e) {
            $this->assertSame(RateError::KEY_UNAVAILABLE, $e->getWinterErrorCode());
        }
    }

    public function testNoRequestKeyGlobalBucket(): void {
        $reg = self::registry(['winter.resilience.ratelimit.store' => 'local']);
        $a = new RateLimited(name: 'bg', limit: 5, key: KeySource::HEADER, keyHeader: 'X-K', onNoRequest: 'global');
        $this->assertSame(['norequest', '*'], $reg->keyFor($a, null, [], null, 'bg'), 'apart from HTTP clients');
        $this->assertSame(['argument', 't1'], $reg->keyFor(new RateLimited(name: 'x', limit: 1, key: KeySource::ARGUMENT,
            keyExpression: '#{t}'), null, [], fn() => 't1', 'x'), 'argument keys need no request');
    }
}
