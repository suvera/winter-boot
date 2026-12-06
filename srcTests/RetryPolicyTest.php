<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/ForeignExceptionStubs.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\resilience\retry\ExponentialBackOff;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\security\core\exception\AccessDeniedException;
use dev\winterframework\security\core\exception\AuthenticationRequiredException;
use dev\winterframework\util\concurrent\CancelledException;
use dev\winterframework\util\concurrent\LockException;
use dev\winterframework\validation\MethodConstraintViolationException;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\client\HttpServerErrorException;
use dev\winterframework\web\problem\ErrorResponseException;
use winterBootTests\Support\TestCase;

class RetryPolicyTestNotFound extends HttpRestException {
    public function __construct() {
        parent::__construct(ErrorResponseException::httpStatus(404), 'nf');
    }
}

/** Design 04 §5.4-§6.3: policies, backoff, classification, precedence (pure). */
final class RetryPolicyTest extends TestCase {

    public function testExponentialDelaysCapped(): void {
        $b = new ExponentialBackOff(100, 2.0, 500, 0.0);
        $this->assertSame([100, 200, 400, 500, 500], array_map(fn($n) => $b->delayMs($n), [2, 3, 4, 5, 6]));
    }

    public function testJitterWithinBounds(): void {
        $b = new ExponentialBackOff(1000, 2.0, 5000, 0.1);
        $seen = [];
        for ($i = 0; $i < 1000; $i++) {
            $d = $b->delayMs(2);
            $this->assertTrue($d >= 900 && $d <= 1100, (string)$d);
            $seen[$d] = true;
        }
        $this->assertTrue(count($seen) > 10, 'jitter varies');
    }

    public function testClassificationNoRetryWins(): void {
        $p = RetryPolicy::builder()->retryOn(\RuntimeException::class)->noRetryOn(LockException::class)->build();
        $this->assertFalse($p->shouldRetry(new LockException('x'), 1));
        $this->assertTrue($p->shouldRetry(new \RuntimeException('x'), 1));
        $this->assertFalse($p->shouldRetry(new \LogicException('x'), 1), 'not in retryOn');
    }

    public function testEmptyRetryOnMeansException(): void {
        $p = RetryPolicy::builder()->build();
        $this->assertTrue($p->shouldRetry(new \RuntimeException('x'), 1));
        $this->assertTrue($p->shouldRetry(new \Exception('x'), 1));
    }

    public function testErrorsNeverRetried(): void {
        $p = RetryPolicy::builder()->retryIf(fn() => true)->build();
        $this->assertFalse($p->shouldRetry(new \TypeError('x'), 1));
        $this->assertFalse($p->shouldRetry(new \Error('x'), 1));
    }

    public function testClientHttpErrorsNeverRetried(): void {
        $p = RetryPolicy::builder()->build();
        $this->assertFalse($p->shouldRetry(new RetryPolicyTestNotFound(), 1));
        $this->assertFalse($p->shouldRetry(new HttpRestException(ErrorResponseException::httpStatus(400), 'x'), 1));
    }

    public function testExplicitRetryOnOverridesBuiltInList(): void {
        $p = RetryPolicy::builder()->retryOn(RetryPolicyTestNotFound::class)->build();
        $this->assertTrue($p->shouldRetry(new RetryPolicyTestNotFound(), 1));
        $this->assertFalse($p->shouldRetry(new HttpRestException(ErrorResponseException::httpStatus(400), 'x'), 1));
    }

    public function testSupertypeInRetryOnDoesNotReenableBuiltIns(): void {
        foreach ([[\Exception::class], [\RuntimeException::class]] as $retryOn) {
            $p = RetryPolicy::builder()->retryOn(...$retryOn)->build();
            foreach ([
                new HttpRestException(ErrorResponseException::httpStatus(409), 'x'),
                new MethodConstraintViolationException([], 'A::b'),
                new AccessDeniedException(),
                new AuthenticationRequiredException(),
            ] as $t) {
                $this->assertFalse($p->shouldRetry($t, 1), $t::class . ' with ' . $retryOn[0]);
            }
        }
    }

    public function testRemoteClientErrorNotRetriedExcept408And429(): void {
        foreach ([RetryPolicy::builder()->build(), RetryPolicy::builder()->retryOn(\Exception::class)->build()] as $p) {
            foreach ([400, 401, 404] as $s) {
                $this->assertFalse($p->shouldRetry(new HttpClientErrorException($s, 'x'), 1), (string)$s);
            }
            foreach ([408, 429] as $s) {
                $this->assertTrue($p->shouldRetry(new HttpClientErrorException($s, 'x'), 1), (string)$s);
            }
            foreach ([502, 503, 504] as $s) {
                $this->assertTrue($p->shouldRetry(new HttpServerErrorException($s, 'x'), 1), (string)$s);
            }
        }
        $p = RetryPolicy::builder()->retryOn(HttpClientErrorException::class)->build();
        $this->assertTrue($p->shouldRetry(new HttpClientErrorException(404, 'x'), 1));

        // A 429 waits for its Retry-After (capped at maxBackoffMs) instead of the shorter computed delay.
        $sleeps = [];
        $exec = new RetryExecutor(function (int $ms) use (&$sleeps) {
            $sleeps[] = $ms;
        });
        $run = function (int $cap) use ($exec) {
            $n = 0;
            return $exec->run('t', RetryPolicy::builder()->maxAttempts(2)->backoff(10, 2.0, $cap, 0.0)->build(),
                function () use (&$n) {
                    if (++$n === 1) {
                        throw new HttpClientErrorException(429, 'Too Many', ['Retry-After' => ['2']]);
                    }
                    return 'ok';
                });
        };
        $this->assertSame('ok', $run(5000));
        $this->assertSame('ok', $run(700));
        $this->assertSame([2000, 700], $sleeps);
    }

    public function testRemote500NotRetriedByDefault(): void {
        foreach ([RetryPolicy::builder()->build(), RetryPolicy::builder()->retryOn(\Exception::class)->build()] as $p) {
            foreach ([500, 501, 505] as $s) {
                $this->assertFalse($p->shouldRetry(new HttpServerErrorException($s, 'x'), 1), (string)$s);
            }
        }
        $p = RetryPolicy::builder()->retryOn(HttpServerErrorException::class)->build();
        $this->assertTrue($p->shouldRetry(new HttpServerErrorException(500, 'x'), 1));
    }

    public function testErrorAndCancelledNeverOverridable(): void {
        try {
            RetryPolicy::builder()->retryOn(\TypeError::class);
            $this->assertTrue(false, 'must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'never be retried'), $e->getMessage());
        }
        try {
            (new Retryable(retryOn: [\TypeError::class]))->init(\dev\winterframework\reflection\ref\RefMethod::getInstance(
                new \ReflectionMethod(RetryPolicyTestSvc::class, 'run')));
            $this->assertTrue(false, 'boot validation must throw');
        } catch (AnnotationException) {
        }
        $p = RetryPolicy::builder()->retryOn(\Exception::class)->build();
        $this->assertFalse($p->shouldRetry(new CancelledException('x'), 1));
    }

    public function testMaxElapsedStopsBeforeOvershoot(): void {
        $sleeps = [];
        $exec = new RetryExecutor(function (int $ms) use (&$sleeps) {
            $sleeps[] = $ms;
            usleep($ms * 1000);
        });
        $n = 0;
        try {
            // Budget 1000 ms, 400 ms delays: two sleeps fit (800 ms), a third would overshoot.
            $exec->run('budget', RetryPolicy::builder()->maxAttempts(10)->fixedBackoff(400)->maxElapsedMs(1000)->build(),
                function () use (&$n) {
                    $n++;
                    throw new \RuntimeException('x');
                });
        } catch (\RuntimeException) {
        }
        $this->assertSame([400, 400], $sleeps, 'a third sleep would overshoot the budget');
        $this->assertSame(3, $n);
    }

    public function testNamedPolicyMergePrecedence(): void {
        $props = new McpTestProps([
            'winter.resilience.retry.default.backoffMs' => 50,
            'winter.resilience.retry.default.noRetryOn' => [\LogicException::class],
            'winter.resilience.retry.policies.payments.maxAttempts' => 5,
            'winter.resilience.retry.policies.payments.maxBackoffMs' => 9000,
            'winter.resilience.retry.policies.payments.retryOn' => [LockException::class],
            'winter.resilience.retry.policies.payments.noRetryOn' => [\DomainException::class],
        ]);
        $reg = new RetryPolicyRegistry();
        $reg->configure(ClassResources::ofValues(), $props);

        $p = $reg->resolve(new Retryable(maxAttempts: 3, policy: 'payments'), 'A::a');
        $this->assertSame(3, $p->maxAttempts(), 'an attribute equal to the built-in still beats the policy');
        $this->assertSame(9000, $p->maxBackoffMs(), 'unset attribute params take the policy');
        $this->assertSame(50, $p->backOff()->initialMs, 'then default.*');
        $this->assertSame(2.0, $p->backOff()->multiplier, 'then the built-in');
        $this->assertSame([LockException::class], $p->retryOn());
        $this->assertSame([\DomainException::class, \LogicException::class], $p->noRetryOn(), 'noRetryOn lists merge');

        $q = $reg->resolve(new Retryable(retryOn: [\RuntimeException::class], noRetryOn: [\OverflowException::class], policy: 'payments'), 'A::b');
        $this->assertSame(5, $q->maxAttempts());
        $this->assertSame([\RuntimeException::class], $q->retryOn(), 'retryOn lists replace');
        $this->assertSame([\OverflowException::class, \DomainException::class, \LogicException::class], $q->noRetryOn());

        try {
            $reg->resolve(new Retryable(policy: 'nope'), 'A::c');
            $this->assertTrue(false, 'unknown policy');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'unknown policy'), $e->getMessage());
        }
    }

    public function testBadConfigFailsBoot(): void {
        foreach ([
            ['winter.resilience.retry.default.maxAttempts' => 50],
            ['winter.resilience.retry.default.jitter' => 2.0],
            ['winter.resilience.retry.policies.p.retryOn' => [\TypeError::class]],
            ['winter.resilience.retry.policies.p.backoffMs' => 'abc'],
            ['winter.resilience.retry.default.noRetryOn' => ['No\\Such\\Klass']],
        ] as $values) {
            try {
                (new RetryPolicyRegistry())->configure(ClassResources::ofValues(), new McpTestProps($values));
                $this->assertTrue(false, 'must fail: ' . json_encode($values));
            } catch (AnnotationException) {
            }
        }
    }
}

class RetryPolicyTestSvc {
    public function run(): void {
    }
}
