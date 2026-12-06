<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\web\http\HttpRequest;

/**
 * The stable, non-secret id of the authenticated caller (KeySource::
 * PRINCIPAL, 2.4+), or null for anonymous callers (the limit then counts
 * per IP). Pure and per request. The security module implements it.
 */
interface PrincipalKeySource {
    public function principalKey(HttpRequest $request): ?string;
}
