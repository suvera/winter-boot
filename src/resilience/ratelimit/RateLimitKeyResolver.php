<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\web\http\HttpRequest;

/**
 * Custom limiter key (KeySource::CUSTOM, 2.4+). Return the raw key, or
 * null to fall back to the client IP. The framework hashes it; never log
 * it. On a controller it runs before the body is bound: bound what you
 * read from getRawBody().
 */
interface RateLimitKeyResolver {
    public function resolve(?HttpRequest $request, array $arguments): ?string;
}
