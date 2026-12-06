<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;

/** Echoes the 2.4 route attributes (doc 06 C2) as response headers. */
class FixtureRouteInterceptor implements HandlerInterceptor {

    public function preHandle(HttpRequest $request, ResponseEntity $response): bool {
        $route = $request->getAttribute(DispatcherServlet::ATTR_ROUTE);
        $response->withHeader('X-Route', $route instanceof MatchedRequestMapping ? DispatcherServlet::routeLabel($route) : 'none');
        $response->withHeader('X-Routing-Path', (string)$request->getAttribute(DispatcherServlet::ATTR_ROUTING_PATH, 'unset'));
        $response->withHeader('X-WS-Path', (string)$request->getAttribute(DispatcherServlet::ATTR_WEBSOCKET_PATH, 'unset'));
        return true;
    }

    public function postHandle(HttpRequest $request, ResponseEntity $response): void {
    }

    public function afterCompletion(HttpRequest $request, ResponseEntity $response, ?Throwable $ex = null): void {
    }
}
