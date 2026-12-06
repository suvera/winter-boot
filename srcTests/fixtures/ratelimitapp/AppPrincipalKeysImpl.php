<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\resilience\ratelimit\PrincipalKeySource;
use dev\winterframework\stereotype\Component;
use dev\winterframework\web\http\HttpRequest;

/** The principal the interceptor found (the security module provides the real one). */
#[Component]
class AppPrincipalKeysImpl implements PrincipalKeySource {
    public function principalKey(HttpRequest $request): ?string {
        $u = $request->getAttribute('app.user');
        return is_string($u) ? $u : null;
    }
}
