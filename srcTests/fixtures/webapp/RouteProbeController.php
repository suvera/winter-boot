<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\MatchedRequestMapping;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpRequest;
use Swoole\Coroutine;

/** Reads its own route attribute after yielding, so concurrent requests interleave (doc 06 C2). */
#[RestController]
class RouteProbeController {

    private static function seen(HttpRequest $request, float $sleep): array {
        Coroutine::sleep($sleep);
        $route = $request->getAttribute(DispatcherServlet::ATTR_ROUTE);
        return [
            'route' => $route instanceof MatchedRequestMapping ? DispatcherServlet::routeLabel($route) : null,
            'path' => $request->getAttribute(DispatcherServlet::ATTR_ROUTING_PATH),
        ];
    }

    #[GetMapping(path: '/probe/route/slow/{id}')]
    public function slow(HttpRequest $request, #[PathVariable] string $id, #[RequestParam] float $sleep = 0.3): array {
        return self::seen($request, $sleep);
    }

    #[GetMapping(path: '/probe/route/fast/{id}')]
    public function fast(HttpRequest $request, #[PathVariable] string $id, #[RequestParam] float $sleep = 0.02): array {
        return self::seen($request, $sleep);
    }
}
