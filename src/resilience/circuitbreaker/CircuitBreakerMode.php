<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

/**
 * THRESHOLD: closed, open and half-open, driven by failure and slow-call
 * rates. ADAPTIVE: never fully open; each call is refused with a probability
 * that grows as failures outnumber successes (Google SRE client throttling).
 */
enum CircuitBreakerMode: string {
    case THRESHOLD = 'threshold';
    case ADAPTIVE = 'adaptive';
}
