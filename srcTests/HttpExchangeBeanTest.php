<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/** Doc 08 §6.1, §5.2 and §7.4 through a booted app: beans, groups built before the server starts. */
final class HttpExchangeBeanTest extends TestCase {
    private const APP = 'winterBootTests\\fixtures\\httpclientapp\\HttpClientApp';
    private const GROUPS = "    http:\n        clients:\n            groups:\n"
        . "                local:\n                    baseUrl: https://local.test/api\n                    transport: echoTransport\n"
        . "                    interceptors: [tenantInterceptor]\n                    headers:\n                        X-Group: local\n"
        . "                shared:\n                    baseUrl: http://shared.test\n                    restTemplate: sharedClient\n"
        . "                    headers:\n                        X-Group: shared\n"
        . "                    propagate:\n                        headers: [X-Request-Id]\n"
        . "                    apiVersion:\n                        insert: header\n                        default: \"3\"\n";

    private static function get(string $uri, array $headers = []): array {
        return ['method' => 'GET', 'uri' => $uri, 'headers' => $headers, 'ip' => '10.0.0.1'];
    }

    public function testInterfaceAutowiresToProxy(): void {
        $yml = self::GROUPS;
        [$r] = AppBoot::run(self::APP, $yml, [self::get('/hc/item')]);
        $this->assertSame(200, $r['status'], json_encode($r));
        $this->assertSame('https://local.test/api/v1/items/7', $r['body']['url']);
        $h = $r['body']['headers'];
        $this->assertSame('local', $h['X-Group'] ?? null);
        $this->assertSame('t1', $h['X-Tenant'] ?? null, 'interceptors: bean');
        $this->assertSame('yes', $h['X-Configured'] ?? null, 'configurer interceptor');
    }

    public function testGroupNeverMutatesNamedOrDefaultRestTemplateBean(): void {
        [$r] = AppBoot::run(self::APP, self::GROUPS, [self::get('/hc/shared', ['X-Request-Id' => 'rid'])]);
        $this->assertSame(200, $r['status'], json_encode($r));
        $b = $r['body'];
        $this->assertSame('shared', $b['group']['X-Group'] ?? null);
        $this->assertSame('rid', $b['group']['X-Request-Id'] ?? null);
        $this->assertSame('3', $b['group']['API-Version'] ?? null, 'the group sends its API version');
        $this->assertTrue(!isset($b['direct']['API-Version']), 'the named bean never gets the inserter');
        $this->assertTrue(!isset($b['direct']['X-Group']) && !isset($b['direct']['X-Request-Id']), json_encode($b['direct']));
        $this->assertSame(0, $b['sharedCustomizers']);
        $this->assertSame(0, $b['defaultCustomizers']);
        $this->assertTrue($b['byName'], 'registered by name too');
        $this->assertSame(['local', 'shared'], $b['configured'], 'each configurer runs once per group, in the master');
    }

    public function testAppBeanProvidingInterfaceIsBootError(): void {
        $f = AppBoot::failure('winterBootTests\\fixtures\\httpclientclashapp\\ClashApp', '');
        $this->assertSame('WINTER-HTTPCL-0003', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'ClashClient'), $f['message']);
    }

    public function testDuplicateBeanNameIsBootError(): void {
        $f = AppBoot::failure('winterBootTests\\fixtures\\httpclientdupapp\\DupApp', '');
        $this->assertSame('WINTER-HTTPCL-0003', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'OneClient') && str_contains($f['message'], 'TwoClient'), $f['message']);
    }

    public function testGroupsBuiltAndValidatedBeforeServerStart(): void {
        $app = 'winterBootTests\\fixtures\\httpclientbadapp\\BadApp';
        $base = "    http:\n        clients:\n            groups:\n                remote:\n                    baseUrl: https://r.test\n";
        $f = AppBoot::failure($app, $base . "                    interceptors: [noSuchBean]\n");
        $this->assertSame('WINTER-HTTPCL-0012', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'noSuchBean'), $f['message']);
        putenv('WB_BAD_BASEURL=1');
        try {
            $f = AppBoot::failure($app, $base);
        } finally {
            putenv('WB_BAD_BASEURL');
        }
        $this->assertSame('WINTER-HTTPCL-0004', $f['code'], json_encode($f));
        $f = AppBoot::failure($app, '');
        $this->assertSame('WINTER-HTTPCL-0012', $f['code'], 'an unconfigured group: ' . json_encode($f));
        $f = AppBoot::failure($app, $base . "                    auth:\n                        type: relay\n");
        $this->assertSame('WINTER-HTTPCL-0012', $f['code'], json_encode($f));
        $this->assertTrue(str_contains($f['message'], 'TokenRelay'), $f['message']);
    }
}
