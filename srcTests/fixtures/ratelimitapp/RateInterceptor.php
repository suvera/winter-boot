<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;
use winterBootTests\fixtures\AppRunner;

/** Plays an auth interceptor: X-Auth names the principal (as a request attribute) and logs the hooks. */
final class RateInterceptor implements HandlerInterceptor {
    public function preHandle(HttpRequest $request, ResponseEntity $response): bool {
        AppRunner::$events[] = 'preHandle';
        $response->getHeaders()->set('X-Worker-Pid', (string)getmypid());   // which worker answered (Swoole tests)
        $user = $request->getFirstHeader('X-Auth');
        if ($user !== null) {
            $request->setAttribute('app.user', $user);
        }
        return true;
    }

    public function postHandle(HttpRequest $request, ResponseEntity $response): void {
    }

    public function afterCompletion(HttpRequest $request, ResponseEntity $response, ?Throwable $ex = null): void {
        AppRunner::$events[] = 'afterCompletion';
    }
}
