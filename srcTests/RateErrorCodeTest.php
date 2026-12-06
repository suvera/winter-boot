<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\resilience\ratelimit\RateLimitDecision;
use dev\winterframework\resilience\ratelimit\RateLimitExceededException;
use dev\winterframework\resilience\ratelimit\RateLimitKeyUnavailableException;
use dev\winterframework\test\error\ErrorCodeAssert;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.8 error codes (README P10, area RATE). */
final class RateErrorCodeTest extends TestCase {

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([RateError::class], ['RATE']);
        $d = new RateLimitDecision(false, 1, 0, 5, 5, 'local');
        $this->assertSame('WINTER-RATE-0001', ErrorCodes::codeOf(new RateLimitExceededException('l', $d)));
        $this->assertSame('WINTER-RATE-0005', ErrorCodes::codeOf(new RateLimitKeyUnavailableException('x')));
        $this->assertSame('WINTER-RATE-0003', ErrorCodes::codeOf(new \dev\winterframework\resilience\circuitbreaker\CallNotPermittedException('b', 3)));
        $this->assertSame('WINTER-RATE-0009', ErrorCodes::codeOf(new \dev\winterframework\resilience\circuitbreaker\CircuitBreakerException('x')));
        $this->assertSame('WINTER-RATE-0004', ErrorCodes::codeOf(new \dev\winterframework\resilience\shedding\LoadSheddingException()));
        $src = dirname(__DIR__) . '/src';
        $scan = ErrorCodeAssert::scanDirectory($src . '/resilience/ratelimit');
        $this->assertSame([], $scan['uncoded']);
        $scan = ErrorCodeAssert::scanDirectory($src . '/resilience/shedding');
        $this->assertSame([], $scan['uncoded']);
        $scan = ErrorCodeAssert::scanDirectory($src . '/web/http');
        $this->assertSame([], array_filter($scan['uncoded'], fn($k) => $k === 'ClientIpResolver.php', ARRAY_FILTER_USE_KEY));
    }

    public function testDenyPolicyRejectionIsRate0002(): void {
        $e = RateLimitExceededException::storeUnavailable('login');
        $this->assertSame('WINTER-RATE-0002', ErrorCodes::codeOf($e));
        $this->assertSame(503, $e->getStatus()->getValue());
    }

    public function testOnlyTheRejectionsAreClientVisible(): void {
        $visible = [RateError::RATE_LIMITED, RateError::RATE_STORE_UNAVAILABLE, RateError::CIRCUIT_OPEN, RateError::LOAD_SHED];
        foreach (RateError::cases() as $c) {
            $this->assertSame(in_array($c, $visible, true), $c->isClientVisible(), $c->name);
            if ($c->isClientVisible()) {
                $this->assertSame(0, preg_match('/\{|limit \'|circuit \'/i', $c->template()), 'generic template ' . $c->name);
            }
        }
        $this->assertSame('Too many requests', RateError::RATE_LIMITED->template());
        $this->assertSame(RateLimitExceededException::MESSAGE, RateError::RATE_LIMITED->template());
        $this->assertSame(RateLimitExceededException::MESSAGE_UNAVAILABLE, RateError::RATE_STORE_UNAVAILABLE->template());
    }
}
