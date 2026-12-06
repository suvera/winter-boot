<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';
require_once __DIR__ . '/fixtures/breaker/BreakerFixtures.php';

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerException;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerRegistry;
use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\type\StringSet;
use winterBootTests\Fixtures\Breaker\BreakerBadFallbackFixture;
use winterBootTests\Fixtures\Breaker\BreakerConflictFixture;
use winterBootTests\Fixtures\Breaker\BreakerInheritingController;
use winterBootTests\Fixtures\Breaker\BreakerManyFixture;
use winterBootTests\Fixtures\Breaker\BreakerOnController;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.7: the circuit breaker startup checks and the registry's lookups. */
final class CircuitBreakerRegistryTest extends TestCase {

    private static function registry(array $props, array $classes = []): CircuitBreakerRegistry {
        $reg = new CircuitBreakerRegistry();
        $scanner = ClassResourceScanner::getDefaultScanner();
        $attrs = StringSet::ofArray(array_merge(iterator_to_array($scanner->getDefaultStereoTypes()), [CircuitBreaker::class]));
        $res = [];
        foreach ($classes as $c) {
            $res[] = $scanner->scanClass($c, $attrs);
        }
        $reg->configure(ClassResources::ofValues(...$res), new McpTestProps($props));
        $reg->finish(new McpTestCtx());
        return $reg;
    }

    private static function fails(callable $fn, RateError $code, string $needle): void {
        try {
            $fn();
        } catch (AnnotationException $e) {
            if ($e->getWinterErrorCode() !== $code || !str_contains($e->getMessage(), $needle)) {
                throw new AssertionFailed('wrong failure: ' . $e->getWinterErrorCode()->value . ' ' . $e->getMessage());
            }
            return;
        }
        throw new AssertionFailed('nothing thrown');
    }

    public function testNothingDeclaredCreatesNothing(): void {
        $this->assertFalse(self::registry([])->isActive());
    }

    public function testUndeclaredBreakerNameRejected(): void {
        $reg = self::registry(['winter.resilience.circuitbreaker.store' => 'local'], [BreakerManyFixture::class]);
        $this->assertSame('one', $reg->get('one')->getConfig()->name);
        try {
            $reg->get('nope');
            $this->assertTrue(false, 'no breaker was invented');
        } catch (CircuitBreakerException $e) {
            $this->assertSame(RateError::UNKNOWN_CIRCUIT_BREAKER, $e->getWinterErrorCode());
        }
    }

    public function testYmlInstanceIsDeclaredAndOverrides(): void {
        $reg = self::registry(['winter.resilience.circuitbreaker.store' => 'local',
            'winter.resilience.circuitbreaker.instances.payments.failureRateThreshold' => 40,
            'winter.resilience.circuitbreaker.instances.one.openSeconds' => 7], [BreakerManyFixture::class]);
        $this->assertSame(40, $reg->get('payments')->getConfig()->failureRateThreshold, 'for get() in code');
        $this->assertSame(7, $reg->get('one')->getConfig()->openSeconds);
    }

    public function testConflictingSettingsRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.circuitbreaker.store' => 'local'], [BreakerConflictFixture::class]),
            RateError::INVALID_CIRCUIT_BREAKER, 'is declared with different settings');
    }

    public function testMoreThanMaxBreakersRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.circuitbreaker.store' => 'local',
            'winter.resilience.circuitbreaker.maxBreakers' => 1], [BreakerManyFixture::class]),
            RateError::INVALID_CIRCUIT_BREAKER, 'more than winter.resilience.circuitbreaker.maxBreakers (1)');
    }

    public function testUnknownSettingRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.circuitbreaker.instances.pay.openSecs' => 5]),
            RateError::INVALID_CIRCUIT_BREAKER, 'is not a circuit breaker setting');
        self::fails(fn() => self::registry(['winter.resilience.circuitbreaker.instances.pay.minimumCalls' => 0]),
            RateError::INVALID_CIRCUIT_BREAKER, 'minimumCalls must be >= 1');
    }

    public function testInheritedOnControllerRejected(): void {
        self::fails(fn() => self::registry(['winter.resilience.circuitbreaker.store' => 'local'], [BreakerInheritingController::class]),
            RateError::INVALID_CIRCUIT_BREAKER, 'not allowed on a RestController');
    }

    public function testOnControllerRejectedWhenScanned(): void {
        self::fails(fn() => self::registry([], [BreakerOnController::class]),
            RateError::INVALID_CIRCUIT_BREAKER, 'not allowed on a RestController');
    }

    public function testLazyBodyRejected(): void {
        self::fails(fn() => self::registry([], [\winterBootTests\Fixtures\Breaker\BreakerLazyFixture::class]),
            RateError::INVALID_CIRCUIT_BREAKER, 'cannot guard a lazy Generator body');
    }

    public function testUnfitFallbackRejected(): void {
        self::fails(fn() => self::registry([], [BreakerBadFallbackFixture::class]),
            RateError::INVALID_CIRCUIT_BREAKER, "#[CircuitBreaker(fallbackMethod: 'fb')] on");
    }
}
