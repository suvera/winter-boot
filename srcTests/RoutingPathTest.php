<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\web\http\HttpRequest;
use winterBootTests\Support\TestCase;

require_once __DIR__ . '/McpInvokerTest.php';

/** Doc 06 C2 / README P3: one canonical routing path for routing and path-matching interceptors. */
final class RoutingPathTest extends TestCase {

    public function testRoutingPathStripsContextPathAndQuery(): void {
        $this->assertSame('/a/b', DispatcherServlet::routingPath('/ctx/a/b?x=1&y=/z', 'ctx'));
        $this->assertSame('/a/b', DispatcherServlet::routingPath('/ctx/a/b', '/ctx/'));
        $this->assertSame('/', DispatcherServlet::routingPath('/ctx', 'ctx'));
        $this->assertSame('/', DispatcherServlet::routingPath('/ctx/?q', 'ctx'));
        $this->assertSame('/ctxa/b', DispatcherServlet::routingPath('/ctxa/b', 'ctx'), 'segment boundary only');
        $this->assertSame('/', DispatcherServlet::routingPath('?a=b', ''));
        $this->assertSame('/', DispatcherServlet::routingPath('', ''));
    }

    public function testRoutingPathCollapsesSlashes(): void {
        $this->assertSame('/admin/x', DispatcherServlet::routingPath('//admin//x/', ''));
        $this->assertSame('/admin/x', DispatcherServlet::routingPath('/ctx//admin///x', 'ctx'));
        $this->assertSame('/admin/x', DispatcherServlet::routingPath('//ctx/admin/x', 'ctx'));
    }

    public function testRoutingPathMatchesRegistryFindInput(): void {
        // The dispatcher passes stripContextPath(trim(uri, '/')) to find(), which
        // trims and collapses slashes: routingPath() must be that string with a leading "/".
        $cases = [['//a//b', ''], ['/ctx/a', 'ctx'], ['/a/', ''], ['/ctx//a//b/', 'ctx'], ['/', ''], ['/ctx', 'ctx']];
        foreach ($cases as [$uri, $ctx]) {
            $routed = DispatcherServlet::stripContextPath(trim($uri, '/'), $ctx);
            $findInput = (string)preg_replace('/\/+/', '/', trim($routed, '/'));
            $this->assertSame('/' . $findInput, DispatcherServlet::routingPath($uri, $ctx), $uri);
        }
    }

    public function testPercentEncodedSlashNotDecoded(): void {
        $this->assertSame('/adm%69n/x', DispatcherServlet::routingPath('/adm%69n/x', ''));
        $this->assertSame('/a%2Fb', DispatcherServlet::routingPath('/a%2Fb', ''));
        $this->assertSame(0, preg_match('#^/admin(/|$)#', DispatcherServlet::routingPath('/adm%69n/x', '')));
    }

    public function testRoutingPathOfPrefersAttribute(): void {
        $r = new McpStubRequest();
        $this->assertSame('/mcp', DispatcherServlet::routingPathOf($r));
        $r->setAttribute(DispatcherServlet::ATTR_ROUTING_PATH, '/admin/x');
        $this->assertSame('/admin/x', DispatcherServlet::routingPathOf($r, 'ctx'));
        $this->assertTrue($r instanceof HttpRequest);
    }
}
