<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\circuitbreaker\CallNotPermittedException;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerHandle;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerMode;
use dev\winterframework\resilience\circuitbreaker\CircuitConfig;
use dev\winterframework\resilience\circuitbreaker\CircuitState;
use dev\winterframework\resilience\circuitbreaker\LocalCircuitStateStore;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\util\Clock;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\http\HttpStatus;
use winterBootTests\Support\TestCase;

/**
 * Doc 07 §6.5: the breaker's state machine (CircuitBreakerHandle) on the
 * real per-pod store, with an injected clock and random source.
 */
final class CircuitBreakerTest extends TestCase {

    private object $clock;
    /** @var list<array{0: string, 1: string}> */
    private array $transitions = [];
    private float $random = 0.5;

    private function clock(): Clock {
        return $this->clock ??= new class implements Clock {
            public int $ms = 1_000_000_000;

            public function nowMs(): int {
                return $this->ms;
            }
        };
    }

    private function breaker(CircuitConfig $c, ?LocalCircuitStateStore $store = null): CircuitBreakerHandle {
        // One test object runs every test method: start each breaker clean.
        $this->transitions = [];
        $this->random = 0.5;
        $store ??= new LocalCircuitStateStore(8);
        $store->register($c);
        return new CircuitBreakerHandle($c, $store, $this->clock(),
            function (CircuitConfig $c, CircuitState $from, CircuitState $to): void {
                $this->transitions[] = [$from->name, $to->name];
            }, null, fn(): float => $this->random);
    }

    private static function cfg(array $o = []): CircuitConfig {
        return new CircuitConfig(...array_merge(['name' => 'dep', 'minimumCalls' => 4, 'failureRateThreshold' => 50,
            'openSeconds' => 10, 'halfOpenCalls' => 2, 'windowSeconds' => 10], $o));
    }

    private static function ok(CircuitBreakerHandle $b): mixed {
        return $b->execute(fn() => 'ok');
    }

    private static function fail(CircuitBreakerHandle $b, ?\Throwable $t = null): ?\Throwable {
        try {
            $b->execute(function () use ($t) {
                throw $t ?? new \RuntimeException('down');
            });
        } catch (\Throwable $e) {
            return $e;
        }
        return null;
    }

    private function open(CircuitBreakerHandle $b): void {
        for ($i = 0; $i < 4; $i++) {
            self::fail($b);
        }
        $this->assertSame(CircuitState::OPEN, $b->getState());
    }

    public function testStaysClosedBelowMinimumCalls(): void {
        $b = $this->breaker(self::cfg());
        for ($i = 0; $i < 3; $i++) {
            self::fail($b);
        }
        $this->assertSame(CircuitState::CLOSED, $b->getState(), '3 of 3 failed, but minimumCalls is 4');
    }

    public function testOpensAtThresholdAfterMinimumCalls(): void {
        $b = $this->breaker(self::cfg());
        self::ok($b);
        self::ok($b);
        self::fail($b);
        $this->assertSame(CircuitState::CLOSED, $b->getState());
        self::fail($b);   // 2 of 4 = 50 %
        $this->assertSame(CircuitState::OPEN, $b->getState());
        $this->assertSame([['CLOSED', 'OPEN']], $this->transitions);
    }

    public function testOldCallsLeaveTheWindow(): void {
        $b = $this->breaker(self::cfg());
        self::fail($b);
        self::fail($b);
        self::fail($b);
        $this->clock()->ms += 11_000;   // older than the 10 s window
        self::fail($b);
        $this->assertSame(CircuitState::CLOSED, $b->getState(), 'only one failure is in the window');
    }

    public function testSlowCallRateOpens(): void {
        $b = $this->breaker(self::cfg(['slowCallMs' => 100, 'slowCallRateThreshold' => 50]));
        for ($i = 0; $i < 4; $i++) {
            $b->execute(function () {
                $this->clock()->ms += 150;
                return 'slow but fine';
            });
        }
        $this->assertSame(CircuitState::OPEN, $b->getState());
    }

    public function testOpenRejectsWithCallNotPermitted(): void {
        $b = $this->breaker(self::cfg());
        $this->open($b);
        $ran = false;
        $e = self::fail($b, null);
        $this->assertTrue($e instanceof CallNotPermittedException);
        try {
            $b->execute(function () use (&$ran) {
                $ran = true;
            });
        } catch (CallNotPermittedException $e) {
            $this->assertSame(503, $e->getStatus()->getValue());
            $this->assertSame(RateError::CIRCUIT_OPEN, $e->getWinterErrorCode());
            $this->assertSame('Service temporarily unavailable', $e->getMessage());
            $this->assertSame(['Retry-After' => '10'], $e->getResponseHeaders());
            $this->assertSame('dep', $e->getBreakerName());
        }
        $this->assertFalse($ran, 'an open breaker never calls the dependency');
    }

    public function testFallbackOnRejectAndOnFailure(): void {
        $b = $this->breaker(self::cfg());
        $seen = [];
        $fb = function (\Throwable $t) use (&$seen) {
            $seen[] = $t::class;
            return 'fallback';
        };
        $this->assertSame('fallback', $b->execute(fn() => throw new \RuntimeException('x'), $fb));
        $this->open($b);
        $this->assertSame('fallback', $b->execute(fn() => 'never', $fb));
        $this->assertSame([\RuntimeException::class, CallNotPermittedException::class], $seen);
    }

    public function testIgnoredExceptionsNotCounted(): void {
        $b = $this->breaker(self::cfg(['ignoreOn' => [\DomainException::class]]));
        HttpStatus::init();
        foreach ([new HttpRestException(HttpStatus::$NOT_FOUND, 'nf'), new \DomainException('d'),
                     new ConcurrencyLimitExceededException('busy', 1), new CallNotPermittedException('inner')] as $t) {
            for ($i = 0; $i < 4; $i++) {
                $this->assertSame($t, self::fail($b, $t), 'ignored exceptions propagate');
            }
        }
        $this->assertSame(CircuitState::CLOSED, $b->getState());
        $this->assertSame(0, $b->snapshot()->calls, 'neither success nor failure');
        $this->assertTrue($b->isFailure(new \TypeError('e')), '\Error counts');
    }

    public function testRemoteClientErrorIgnoredExcept408And429(): void {
        $b = $this->breaker(self::cfg());
        $this->assertFalse($b->isFailure(new HttpClientErrorException(404, 'x')));
        $this->assertTrue($b->isFailure(new HttpClientErrorException(408, 'x')));
        $this->assertTrue($b->isFailure(new HttpClientErrorException(429, 'x')));
        $named = $this->breaker(self::cfg(['name' => 'named', 'recordOn' => [HttpClientErrorException::class]]));
        $this->assertTrue($named->isFailure(new HttpClientErrorException(404, 'x')), 'named in recordOn');
        $this->assertFalse($named->isFailure(new \RuntimeException('x')), 'not in recordOn: ignored');
    }

    public function testHalfOpenPermitsAndCloses(): void {
        $b = $this->breaker(self::cfg());
        $this->open($b);
        $this->clock()->ms += 10_000;
        [$v1, $t1] = $b->acquire();
        [$v2, $t2] = $b->acquire();
        $this->assertTrue($t1 && $t2, 'two trial permits');
        $this->assertSame(CircuitState::HALF_OPEN, $b->getState());
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException, 'no third trial');
        $b->onResult($v1, true, false, false);
        $b->onResult($v2, true, false, false);
        $this->assertSame(CircuitState::CLOSED, $b->getState());
        $this->assertSame([['CLOSED', 'OPEN'], ['OPEN', 'HALF_OPEN'], ['HALF_OPEN', 'CLOSED']], $this->transitions);
    }

    public function testHalfOpenFailureReopens(): void {
        $b = $this->breaker(self::cfg());
        $this->open($b);
        $this->clock()->ms += 10_000;
        self::ok($b);
        self::fail($b);   // 1 of 2 trials failed = 50 %
        $this->assertSame(CircuitState::OPEN, $b->getState());
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException, 'open again for openSeconds');
    }

    public function testClosingStartsAnEmptyWindow(): void {
        $b = $this->breaker(self::cfg(['minimumCalls' => 1]));
        self::fail($b);
        $this->clock()->ms += 10_000;
        self::ok($b);
        self::ok($b);
        $this->assertSame(CircuitState::CLOSED, $b->getState());
        self::ok($b);
        self::ok($b);
        self::fail($b);   // 1 of 3 in the new window; the old failure is gone
        $this->assertSame(CircuitState::CLOSED, $b->getState(), json_encode($b->snapshot()));
    }

    public function testCallAdmittedWhileClosedIsNotATrial(): void {
        $b = $this->breaker(self::cfg());
        [$slowV, $slowTrial] = $b->acquire();   // a slow call starts while CLOSED
        $this->assertFalse($slowTrial);
        $this->open($b);
        $this->clock()->ms += 10_000;
        [$v] = $b->acquire();                    // HALF_OPEN, trial 1
        $b->onResult($slowV, false, false, false);   // the old call ends now: dropped
        $this->assertSame(0, $b->snapshot()->trialDone);
        $this->assertSame(CircuitState::HALF_OPEN, $b->getState());
        $b->onResult($v, true, false, false);
        $this->assertSame(1, $b->snapshot()->trialDone);
    }

    public function testIgnoredTrialGivesPermitBack(): void {
        $b = $this->breaker(self::cfg(['halfOpenCalls' => 1]));
        $this->open($b);
        $this->clock()->ms += 10_000;
        HttpStatus::init();
        self::fail($b, new HttpRestException(HttpStatus::$BAD_REQUEST, 'bad input'));
        $this->assertSame('ok', self::ok($b), 'the permit came back for a real trial');
        $this->assertSame(CircuitState::CLOSED, $b->getState());
    }

    public function testHalfOpenWithLostTrialReopensAfterDeadline(): void {
        $b = $this->breaker(self::cfg(['halfOpenCalls' => 1, 'halfOpenMaxSeconds' => 20]));
        $this->open($b);
        $this->clock()->ms += 10_000;
        $b->acquire();   // its worker dies: the result never arrives
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException);
        $this->clock()->ms += 20_001;
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException);
        $this->assertSame(CircuitState::OPEN, $b->getState(), 'reopened after the deadline');
        $this->clock()->ms += 10_000;
        $this->assertSame('ok', self::ok($b), 'a new half-open period hands out a trial');
    }

    public function testQuietHealthyDependencyCloses(): void {
        $b = $this->breaker(self::cfg(['halfOpenCalls' => 5, 'halfOpenMaxSeconds' => 20]));
        $this->open($b);
        $this->clock()->ms += 10_000;
        $this->assertSame('ok', self::ok($b), 'trial 1 of 5 came back fine');
        $this->clock()->ms += 25_000;   // past the deadline, but no trial is missing
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('ok', self::ok($b), 'a slow trickle of calls still runs');
        }
        $this->assertSame(CircuitState::CLOSED, $b->getState());
    }

    public function testOnlyOneTransitionWinner(): void {
        $c = self::cfg();
        $store = new LocalCircuitStateStore(8);
        $store->register($c);
        $now = $this->clock()->nowMs();
        $this->assertTrue($store->transition($c, 0, CircuitState::OPEN, $now));
        $this->assertFalse($store->transition($c, 0, CircuitState::OPEN, $now), 'version 0 is gone');
        $this->assertSame(1, $store->snapshot($c, $now)->version);
    }

    public function testUnpublishedDetailsReadSafely(): void {
        $c = self::cfg();
        $store = new LocalCircuitStateStore(8);
        $b = $this->breaker($c, $store);
        $store->bumpWordOnly('dep', CircuitState::HALF_OPEN);   // the winner died before publishing
        $s = $b->snapshot();
        $this->assertFalse($s->published);
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException, 'no trial without details');
        $this->assertFalse($store->transition($c, $s->version, CircuitState::OPEN, $this->clock()->nowMs()),
            'no transition from unpublished details');
    }

    public function testRepairAfterWinnerDiedBeforePublish(): void {
        $c = self::cfg();
        $store = new LocalCircuitStateStore(8);
        $b = $this->breaker($c, $store);
        $store->bumpWordOnly('dep', CircuitState::HALF_OPEN);
        $this->assertFalse($b->snapshot()->published);
        $this->clock()->ms += 1_001;
        $s = $b->snapshot();
        $this->assertTrue($s->published, 'defaults published for the version after 1 s');
        $this->assertSame('ok', self::ok($b), 'trials work again');
    }

    public function testAdaptiveRefusesNothingBelowMinimumCalls(): void {
        $b = $this->breaker(self::cfg(['mode' => CircuitBreakerMode::ADAPTIVE]));   // minimumCalls 4
        $this->random = 0.0;
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('down', self::fail($b)?->getMessage(), 'call ' . ($i + 1) . ' ran');
        }
        self::fail($b);
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException, 'judged from 4 calls on');
    }

    public function testAdaptiveRejectProbability(): void {
        $b = $this->breaker(self::cfg(['mode' => CircuitBreakerMode::ADAPTIVE, 'adaptiveK' => 2.0]));
        for ($i = 0; $i < 10; $i++) {
            self::fail($b);   // random 0.5: once p > 0.5 these are refused, and refused calls count as requests
        }
        $s = $b->snapshot();
        // requests = calls + refused, accepts = 0: p = requests / (requests + 1)
        $this->assertSame(10, $s->calls + $s->rejected);
        $this->assertTrue($s->rejected > 0 && $s->calls >= 1, json_encode($s));
        $this->random = 0.0;
        $this->assertTrue(self::fail($b) instanceof CallNotPermittedException, 'p > 0 refuses at random 0');
        $this->random = 0.999;
        $this->assertSame('ok', self::ok($b), 'never fully open');
        $this->assertSame(CircuitState::CLOSED, $b->getState(), 'ADAPTIVE has no OPEN state');

        $healthy = $this->breaker(self::cfg(['name' => 'healthy', 'mode' => CircuitBreakerMode::ADAPTIVE]));
        $this->random = 0.0;
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('ok', self::ok($healthy), 'p = 0 while successes dominate');
        }
    }
}
