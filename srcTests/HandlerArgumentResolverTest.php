<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/hooks/HookFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\mcp\invoke\DefaultMcpToolInvoker;
use dev\winterframework\mcp\invoke\McpInvocationResult;
use dev\winterframework\mcp\McpToolContext;
use dev\winterframework\mcp\McpToolDefinition;
use dev\winterframework\mcp\McpToolRegistry;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use winterBootTests\Fixtures\Hooks\HookCaller;
use winterBootTests\Fixtures\Hooks\HookCallerResolver;
use winterBootTests\Fixtures\Hooks\HookController;
use winterBootTests\Fixtures\Hooks\HookTools;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** Doc 06 C3 (README P4): HandlerArgumentResolver for endpoints and MCP service tools. */
final class HandlerArgumentResolverTest extends TestCase {

    public function testResolverSuppliesUnannotatedParam(): void {
        $h = new DispatcherHarness([HookController::class]);
        $resolver = new HookCallerResolver();
        $h->interceptors->addArgumentResolver($resolver);
        $h->interceptors->addArgumentResolver($resolver);
        $this->assertSame(1, count($h->interceptors->getArgumentResolvers()), 'same object kept once');
        [$status, $json] = $h->call('GET', '/who', headers: ['X-Caller' => 'ann']);
        $this->assertSame(200, $status);
        $this->assertSame(['name' => 'ann'], $json);
        $this->assertSame(1, $resolver->calls);
    }

    public function testResolverHttpRestExceptionBecomesStatus(): void {
        $h = new DispatcherHarness([HookController::class]);
        $h->interceptors->addArgumentResolver(new HookCallerResolver());
        [$status] = $h->call('GET', '/who');
        $this->assertSame(401, $status, '401, not 400');
    }

    public function testWithoutResolverMissingParamStill400(): void {
        $h = new DispatcherHarness([HookController::class]);
        [$status] = $h->call('GET', '/who', headers: ['X-Caller' => 'ann']);
        $this->assertSame(400, $status);
    }

    public function testResolverNotCalledForOtherRoutes(): void {
        $h = new DispatcherHarness([HookController::class]);
        $resolver = new HookCallerResolver();
        $h->interceptors->addArgumentResolver($resolver);
        [$status] = $h->call('GET', '/admin/x');
        $this->assertSame([200, 0], [$status, $resolver->calls]);
    }

    private static function registry(array $resolvers): McpToolRegistry {
        $res = ClassResources::ofValues(ClassResourceScanner::getDefaultScanner()->scanDefaultClass(HookTools::class));
        return McpToolRegistry::fromResources($res, $resolvers);
    }

    public function testMcpServiceToolSkipsResolverClaimedType(): void {
        $tool = self::registry([new HookCallerResolver()])->find('greet_caller');
        $this->assertSame(['greeting'], array_keys($tool->inputSchema['properties']));
        $this->assertSame(McpToolDefinition::BIND_RESOLVED, $tool->bindings[0]['bind']);

        // Without a resolver the parameter is a schema argument, as before 2.4.
        $plain = self::registry([])->find('greet_caller');
        $this->assertSame(['caller', 'greeting'], array_keys($plain->inputSchema['properties']));
    }

    public function testMcpServiceToolCallGetsResolvedArgument(): void {
        $tool = self::registry([new HookCallerResolver()])->find('greet_caller');
        $registry = new InterceptorRegistry();
        $registry->addArgumentResolver(new HookCallerResolver());
        $h = new DispatcherHarness([HookController::class], beans: [HookTools::class => new HookTools()]);
        $invoker = new DefaultMcpToolInvoker($h->appCtx, $h->dispatcher, '', $registry);

        $ok = $invoker->invoke($tool, ['greeting' => 'hello'],
            new McpToolContext($tool, 1, new McpStubRequest(['X-Caller' => 'bob'])));
        $this->assertSame(McpInvocationResult::OK, $ok->status);
        $this->assertSame(['text' => 'hello bob'], $ok->value);

        $denied = $invoker->invoke($tool, [], new McpToolContext($tool, 2, new McpStubRequest()));
        $this->assertSame(McpInvocationResult::DENIED, $denied->status, 'resolver 401 is a denial');

        $noResolver = new DefaultMcpToolInvoker($h->appCtx, $h->dispatcher, '');
        $internal = $noResolver->invoke($tool, [], new McpToolContext($tool, 3, new McpStubRequest(['X-Caller' => 'x'])));
        $this->assertSame(McpInvocationResult::INTERNAL, $internal->status);
        $this->assertTrue(new HookCaller('z') instanceof HookCaller);
    }
}
