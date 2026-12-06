<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/ForeignExceptionStubs.php';

use dev\winterframework\core\aop\ex\AopException;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\resilience\circuitbreaker\CallNotPermittedException;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\resilience\ratelimit\RateLimitExceededException;
use dev\winterframework\resilience\support\FailureClassifier;
use dev\winterframework\security\core\exception\AccessDeniedException;
use dev\winterframework\security\core\exception\AuthenticationRequiredException;
use dev\winterframework\util\concurrent\CancelledException;
use dev\winterframework\validation\MethodConstraintViolationException;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\client\HttpServerErrorException;
use dev\winterframework\web\problem\ErrorResponseException;
use winterBootTests\Support\TestCase;

/** Design 04 §6.3: which failures may be retried (pure). */
final class FailureClassifierTest extends TestCase {

    private static function rest(int $status): HttpRestException {
        return new HttpRestException(ErrorResponseException::httpStatus($status), 'x');
    }

    public function testIsRemoteClientError(): void {
        foreach ([400, 401, 403, 404, 409, 422] as $s) {
            $this->assertTrue(FailureClassifier::isRemoteClientError(new HttpClientErrorException($s, 'x')), (string)$s);
        }
        $this->assertFalse(FailureClassifier::isRemoteClientError(new HttpClientErrorException(408, 'x')));
        $this->assertFalse(FailureClassifier::isRemoteClientError(new HttpClientErrorException(429, 'x')));
        $this->assertFalse(FailureClassifier::isRemoteClientError(new HttpServerErrorException(500, 'x')));
    }

    public function testIsRetryableRemoteStatus(): void {
        $yes = [];
        for ($s = 100; $s <= 599; $s++) {
            if (FailureClassifier::isRetryableRemoteStatus($s)) {
                $yes[] = $s;
            }
        }
        $this->assertSame([408, 429, 502, 503, 504], $yes);
    }

    public function testIsClientErrorOnly4xx(): void {
        $this->assertTrue(FailureClassifier::isClientError(self::rest(400)));
        $this->assertTrue(FailureClassifier::isClientError(self::rest(499)));
        $this->assertFalse(FailureClassifier::isClientError(new ConcurrencyLimitExceededException('l', 1)));
        $this->assertFalse(FailureClassifier::isClientError(self::rest(500)));
        $this->assertFalse(FailureClassifier::isClientError(new \RuntimeException('x')));
    }

    public function testNeverRetryTable(): void {
        $cases = [
            [new MethodConstraintViolationException([], 'A::b'), MethodConstraintViolationException::class],
            [new AccessDeniedException(), AccessDeniedException::class],
            [new AuthenticationRequiredException(), AuthenticationRequiredException::class],
            [new ConcurrencyLimitExceededException('l', 1), ConcurrencyLimitExceededException::class],
            [new CallNotPermittedException(), CallNotPermittedException::class],
            [new RateLimitExceededException('l', null), RateLimitExceededException::class],
            [new AopException('x'), AopException::class],
            [self::rest(404), HttpRestException::class],
            [new HttpClientErrorException(404, 'x'), HttpClientErrorException::class],
            [new HttpServerErrorException(500, 'x'), HttpServerErrorException::class],
        ];
        foreach ($cases as [$t, $entry]) {
            $this->assertTrue(FailureClassifier::isNeverRetry($t), $t::class . ' stops by default');
            $this->assertTrue(FailureClassifier::isNeverRetry($t, [\Exception::class, \RuntimeException::class]),
                $t::class . ' is not re-enabled by a supertype');
        }
        // Named explicitly (the entry itself) re-enables single-entry matches.
        $this->assertFalse(FailureClassifier::isNeverRetry(self::rest(404), [HttpRestException::class]));
        $this->assertFalse(FailureClassifier::isNeverRetry(new HttpClientErrorException(404, 'x'), [HttpClientErrorException::class]));
        $this->assertFalse(FailureClassifier::isNeverRetry(new HttpServerErrorException(500, 'x'), [HttpServerErrorException::class]));
        $this->assertFalse(FailureClassifier::isNeverRetry(new AopException('x'), [AopException::class]));
        // AccessDenied matches the 4xx rule and its own entry: both must be named.
        $this->assertTrue(FailureClassifier::isNeverRetry(new AccessDeniedException(), [HttpRestException::class]));
        $this->assertFalse(FailureClassifier::isNeverRetry(new AccessDeniedException(), [AccessDeniedException::class]));
        // Retryable remote statuses are not on the list.
        foreach ([408, 429] as $s) {
            $this->assertFalse(FailureClassifier::isNeverRetry(new HttpClientErrorException($s, 'x')));
        }
        foreach ([502, 503, 504] as $s) {
            $this->assertFalse(FailureClassifier::isNeverRetry(new HttpServerErrorException($s, 'x')));
        }
        $this->assertFalse(FailureClassifier::isNeverRetry(new \RuntimeException('io')));
    }

    public function testNeverOverridable(): void {
        $this->assertTrue(FailureClassifier::isNeverOverridable(new \TypeError()));
        $this->assertTrue(FailureClassifier::isNeverOverridable(new \ArgumentCountError()));
        $this->assertTrue(FailureClassifier::isNeverOverridable(new CancelledException()));
        $this->assertFalse(FailureClassifier::isNeverOverridable(new \RuntimeException()));
        $this->assertTrue(FailureClassifier::isNeverOverridableClass(\TypeError::class));
        $this->assertTrue(FailureClassifier::isNeverOverridableClass(CancelledException::class));
        $this->assertFalse(FailureClassifier::isNeverOverridableClass(\Exception::class));
    }

    public function testRetryAfterParsing(): void {
        $e = new HttpClientErrorException(429, 'x', ['retry-after' => ['2']]);
        $this->assertSame(2000, FailureClassifier::retryAfterMs($e));
        $this->assertSame(500, FailureClassifier::retryAfterMs($e, 500), 'capped');
        $date = new HttpServerErrorException(503, 'x', ['Retry-After' => [gmdate('D, d M Y H:i:s', 1000 + 3) . ' GMT']]);
        $this->assertSame(3000, FailureClassifier::retryAfterMs($date, PHP_INT_MAX, 1000));
        $this->assertNull(FailureClassifier::retryAfterMs(new HttpServerErrorException(503, 'x')));
        $this->assertNull(FailureClassifier::retryAfterMs(new HttpServerErrorException(503, 'x', ['Retry-After' => ['soon']])));
        $this->assertNull(FailureClassifier::retryAfterMs(new \RuntimeException('x')));
    }
}
