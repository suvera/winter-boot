<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\mcp\invoke\DefaultMcpToolInvoker;
use dev\winterframework\mcp\invoke\McpInvocationResult;
use dev\winterframework\mcp\McpServer;
use dev\winterframework\mcp\McpToolRegistry;
use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use winterBootTests\Fixtures\Validation\VInnerService;
use winterBootTests\Fixtures\Validation\VMcpService;
use winterBootTests\Fixtures\Validation\VPathController;
use winterBootTests\Fixtures\Validation\VUserController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\NativeAdvice;
use winterBootTests\Support\TestCase;

/**
 * MCP tools and validation (2.4+): a #[Validated] tool method's own
 * violations are tool errors listing the fields; a deeper internal
 * service's violation stays an internal error.
 */
final class McpValidationTest extends TestCase {

    private function callTool(string $name, array $args): array {
        $h = new DispatcherHarness([VPathController::class], [], [], null, null, [
            VMcpService::class => new VMcpService(),
        ]);
        VMcpService::$inner = new VInnerService();
        $res = ClassResources::ofValues();
        $res[] = ClassResourceScanner::getDefaultScanner()->scanDefaultClass(VMcpService::class);
        $server = new McpServer(
            McpToolRegistry::fromResources($res),
            new DefaultMcpToolInvoker($h->appCtx, $h->dispatcher, ''),
            ['name' => 't', 'version' => '1'],
            '',
            $h->appCtx
        );
        NativeAdvice::activate([VMcpService::class, VInnerService::class], $h->appCtx);
        try {
            $r = $server->handle(
                ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]],
                new McpStubRequest(['Authorization' => 'Bearer good'], '{}')
            );
        } finally {
            NativeAdvice::deactivate();
        }
        return $r['result'];
    }

    public function testServiceToolViolationIsToolErrorWithFieldList(): void {
        $r = $this->callTool('v_transfer', ['iban' => 'x', 'amount' => 0]);
        $this->assertTrue($r['isError'], json_encode($r));
        $this->assertSame('Validation failed: iban: has an invalid format; amount: must be greater than or equal to 0.01',
            $r['content'][0]['text']);

        $r = $this->callTool('v_direct', ['n' => 0]);
        $this->assertTrue($r['isError']);
        $this->assertSame('Validation failed: n: must be greater than or equal to 1', $r['content'][0]['text'],
            'the tool method\'s own #[Validated] arguments are the tool\'s arguments');

        $r = $this->callTool('v_transfer', ['iban' => 'DE1234', 'amount' => 1]);
        $this->assertFalse($r['isError'], json_encode($r));
    }

    public function testNestedServiceViolationStaysInternalError(): void {
        $r = $this->callTool('v_nested', ['n' => 0]);
        $this->assertTrue($r['isError']);
        $this->assertSame('internal error', $r['content'][0]['text']);
        $this->assertFalse(str_contains(json_encode($r), 'n: must'), 'internal parameter names never reach the model');
    }

    public function testRestToolViolationBodyReachesModel(): void {
        $h = new DispatcherHarness([VUserController::class]);
        [$status, , , $raw] = $h->call('POST', '/v/users', [], ['username' => 'A', 'email' => 'bob@example.com']);
        $this->assertSame(400, $status);
        $tool = McpToolRegistry::fromResources(ClassResources::ofValues(
            ClassResourceScanner::getDefaultScanner()->scanDefaultClass(VMcpService::class)
        ))->find('v_direct');
        $result = DefaultMcpToolInvoker::mapRestResponse($tool, 400, 'Bad Request', 'application/json', $raw);
        $this->assertSame(McpInvocationResult::TOOL_ERROR, $result->status);
        $this->assertTrue(str_contains($result->message, '"field":"username"'), $result->message);
        $this->assertTrue(str_contains($result->message, '"code":"Length"'), $result->message);
    }
}
