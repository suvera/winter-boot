<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/**
 * Doc 06 C1 (README P3): an interceptor a module adds in init() runs before
 * the app's WebMvcConfigurer interceptors, because loadModules() runs before
 * runBootApp(). C3: a resolver added in init() is known when MCP tools are
 * derived (buildMcp() runs after configureWebMvc()). Boots the fixture app
 * through the real runner in a subprocess (boot mutates process statics).
 */
final class ModuleInterceptorOrderTest extends TestCase {

    /** @return array<int, array{status: int, body: mixed, order: string[]}> */
    private static function boot(array $requests, bool $moduleEnabled = true, string $extra = ''): array {
        $out = self::run($requests, $moduleEnabled, $extra);
        if (preg_match('/^RESULT (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot failed: ' . substr($out, -2000));
        }
        return json_decode($m[1], true);
    }

    /** @return array{class: string, message: string} */
    private static function bootFailure(bool $moduleEnabled, string $extra = ''): array {
        $out = self::run([], $moduleEnabled, $extra);
        if (preg_match('/^BOOTFAIL (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot did not fail: ' . substr($out, -2000));
        }
        return json_decode($m[1], true);
    }

    private static function run(array $requests, bool $moduleEnabled, string $extra): string {
        $dir = sys_get_temp_dir() . '/wb-hookapp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $enabled = $moduleEnabled ? 'true' : 'false';
        file_put_contents($dir . '/application.yml', <<<YML
server:
    port: 0
winter:
    application:
        name: hookapp
        id: hookapp
        version: 1.0.0
$extra
modules:
    - module: winterBootTests\\fixtures\\hookapp\\module\\HookModule
      enabled: $enabled
YML);
        file_put_contents($dir . '/logger.yml', "loggers:\n    hook:\n        handlers: [ nul ]\nhandlers:\n    nul:\n"
            . "        class: Monolog\\Handler\\NullHandler\n");
        file_put_contents($dir . '/requests.json', json_encode($requests));
        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/boot-hookapp.php')
                . ' -c ' . escapeshellarg($dir) . ' ' . escapeshellarg($dir . '/requests.json') . ' 2>&1';
            $out = (string)shell_exec($cmd);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($dir);
        }
        return $out;
    }

    public function testModuleInitInterceptorRunsBeforeWebMvcConfigurerInterceptor(): void {
        [$r] = self::boot([['GET', '/other', [], '']]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['module', 'app'], $r['order']);
    }

    public function testModuleInitInterceptorFirstAcrossPatternGroups(): void {
        // The app registers "^/api" before ".*". The module created the ".*" group
        // in init(), so that group (module, then the app's ".*") runs before "^/api".
        [$r] = self::boot([['GET', '/api/ping', ['X-Caller' => 'ann'], '']]);
        $this->assertSame(['module', 'app', 'api'], $r['order']);
        $this->assertSame(['pong' => 'ann'], $r['body'], 'the module init() resolver supplies the parameter');
    }

    public function testBootedMcpServiceToolUsesModuleAndAppResolvers(): void {
        // HookCaller's resolver comes from the module's init(), HookTenant's from the app's
        // WebMvcConfigurer: both run before buildMcp() (2.4+).
        $headers = ['Accept' => 'application/json, text/event-stream', 'X-Caller' => 'bob', 'X-Tenant' => 't1'];
        [$list, $call, $rest] = self::boot([
            ['POST', '/mcp', $headers, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])],
            ['POST', '/mcp', $headers, json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'greet_caller', 'arguments' => ['greeting' => 'hello']]])],
            ['POST', '/mcp', $headers, json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
                'params' => ['name' => 'ping_api', 'arguments' => new \stdClass()]])],
        ]);
        $restText = $rest['body']['result']['content'][0]['text'] ?? '';
        $this->assertSame(['pong' => 'bob'], json_decode($restText, true), 'REST tool resolved through the dispatcher: '
            . json_encode($rest['body']));
        $this->assertSame(200, $list['status'], json_encode($list));
        $tools = [];
        foreach ($list['body']['result']['tools'] ?? [] as $t) {
            $tools[$t['name']] = array_keys($t['inputSchema']['properties'] ?? []);
        }
        $this->assertSame(['greeting'], $tools['greet_caller'] ?? null, json_encode($list['body']));
        $this->assertSame([], $tools['ping_api'] ?? null, 'a REST tool leaves the resolved parameter out too');
        $this->assertSame(200, $call['status'], json_encode($call));
        $text = $call['body']['result']['content'][0]['text'] ?? '';
        $this->assertSame(['text' => 'hello bob@t1'], json_decode($text, true), json_encode($call['body']));
        $this->assertFalse($call['body']['result']['isError'] ?? true);
    }

    public function testStereoTypedAttributeWithRequiredArgumentIsNotABean(): void {
        // HookLabel's constructor needs a string: before 2.4 boot validated it as a bean and failed.
        [$r] = self::boot([['GET', '/labelled', [], '']]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['labelled' => true], $r['body']);
    }

    public function testDisabledModuleAttributeFailsBoot(): void {
        $f = self::bootFailure(false);
        $this->assertSame('dev\\winterframework\\exception\\InvalidSyntaxException', $f['class']);
        $this->assertTrue(str_contains($f['message'], '#[NeedsHookModule] on winterBootTests\\fixtures\\hookapp\\HookAppController::other()'
            . ' needs module winterBootTests\\fixtures\\hookapp\\module\\HookModule'), $f['message']);
    }

    public function testAllowInertWithoutDevProfileFailsBoot(): void {
        $extra = "    stereotypes:\n        allowInert: [ 'winterBootTests\\fixtures\\hookapp\\module\\HookModule' ]";
        $f = self::bootFailure(false, $extra);
        $this->assertTrue(str_contains($f['message'], 'honoured only in a dev or test boot profile'), $f['message']);
    }
}
