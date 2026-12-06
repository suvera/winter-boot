<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\breakerapp;

use dev\winterframework\resilience\circuitbreaker\CallNotPermittedException;
use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\Service;

/** Calls a pretend remote dependency; $fail makes it fail. */
#[Service]
class PaymentClient {
    public int $attempts = 0;

    #[CircuitBreaker(name: 'pay', minimumCalls: 2, openSeconds: 30)]
    public function charge(bool $fail): string {
        if ($fail) {
            throw new \RuntimeException('payment service down');
        }
        return 'charged';
    }

    #[CircuitBreaker(name: 'quote', minimumCalls: 2, openSeconds: 30, fallbackMethod: 'cachedQuote')]
    public function quote(bool $fail, string $currency = 'EUR'): string {
        if ($fail) {
            throw new \RuntimeException('quote service down');
        }
        return 'live ' . $currency;
    }

    public function cachedQuote(\Throwable $e, bool $fail, string $currency): string {
        return 'cached ' . $currency . ' after ' . (new \ReflectionClass($e))->getShortName();
    }

    /** Retry outside the breaker (-500 around -400): the breaker's fallback must not end the retries. */
    #[Retryable(maxAttempts: 3, backoffMs: 0)]
    #[CircuitBreaker(name: 'retried', minimumCalls: 3, openSeconds: 30, fallbackMethod: 'notPermitted')]
    public function retried(bool $fail): string {
        $this->attempts++;
        if ($fail) {
            throw new \RuntimeException('down');
        }
        return 'fine';
    }

    public function notPermitted(\Throwable $e, bool $fail): string {
        return 'breaker fallback for ' . (new \ReflectionClass($e))->getShortName();
    }

    /** Shares the 'pay' breaker by name. */
    #[CircuitBreaker(name: 'pay', minimumCalls: 2, openSeconds: 30)]
    public function refund(): string {
        return 'refunded';
    }

    /** Only for CallNotPermittedException: a failure propagates even with a fallback. */
    #[CircuitBreaker(name: 'stock', minimumCalls: 1, openSeconds: 30, fallbackMethod: 'stockUnknown')]
    public function stock(bool $fail): string {
        if ($fail) {
            throw new \RuntimeException('stock down');
        }
        return 'in stock';
    }

    public function stockUnknown(CallNotPermittedException $e, bool $fail): string {
        return 'unknown';
    }
}
