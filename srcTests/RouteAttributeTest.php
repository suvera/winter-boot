<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/hooks/HookFixtures.php';

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\MatchedRequestMapping;
use winterBootTests\Fixtures\Hooks\HookController;
use winterBootTests\Fixtures\Hooks\HookRecorder;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** Doc 06 C2: the matched route and the routing path are request attributes before interceptors run. */
final class RouteAttributeTest extends TestCase {

    public function testMatchedRouteAvailableInPreHandle(): void {
        $rec = new HookRecorder();
        $h = new DispatcherHarness([HookController::class], ['server.context-path' => '/ctx'], interceptor: $rec);
        [$status] = $h->call('GET', '/ctx/admin/x/');
        $this->assertSame(200, $status);
        $this->assertSame(1, count($rec->seen));
        $route = $rec->seen[0]['route'];
        $this->assertTrue($route instanceof MatchedRequestMapping, 'route attribute set');
        $this->assertSame('/admin/x', DispatcherServlet::routeLabel($route));
        $this->assertSame('/admin/x', $rec->seen[0]['routingPath'], 'context path and trailing slash stripped');
        $this->assertSame(null, $rec->seen[0]['wsPath'], 'handshake attribute only on handshakes');
    }

    public function testNoRouteAttributeOn404(): void {
        $rec = new HookRecorder();
        $h = new DispatcherHarness([HookController::class], interceptor: $rec);
        [$status, , $res] = $h->call('GET', '/nope/x');
        $this->assertSame(404, $status);
        $this->assertSame([], $rec->seen, 'no interceptor runs for an unknown route');
        $this->assertTrue($res->getStatus()->getValue() === 404);
    }

    public function testInvalidInterceptorPatternNamesThePattern(): void {
        $registry = new \dev\winterframework\core\web\config\InterceptorRegistry();
        try {
            $registry->addInterceptor(new HookRecorder(), '^/api');
        } catch (\dev\winterframework\exception\InvalidSyntaxException $e) {
            // Before 2.4 the message showed a literal "$regexPath".
            $this->assertSame('HandlerInterceptor Path expression is invalid "^/api"', $e->getMessage());
            $this->assertSame('WINTER-WEB-0090', \dev\winterframework\exception\code\ErrorCodes::codeOf($e));
            return;
        }
        throw new \winterBootTests\Support\AssertionFailed('expected InvalidSyntaxException');
    }
}
