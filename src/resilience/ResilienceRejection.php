<?php
declare(strict_types=1);

namespace dev\winterframework\resilience;

/**
 * Marker for a call refused locally by a resilience component before the
 * protected code ran (concurrency limit; circuit breaker, rate limit and
 * load shedding in later designs). The dispatcher logs it as one INFO
 * line without a stack trace, and retries never retry it.
 */
interface ResilienceRejection {
}
