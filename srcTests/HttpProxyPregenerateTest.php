<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/** Doc 08 §7.3: bin/winter-http-proxies.php pre-generates proxies for proxyMode: pregenerated. */
final class HttpProxyPregenerateTest extends TestCase {
    private const APP = 'winterBootTests\\fixtures\\httpclientapp\\HttpClientApp';
    private const GROUPS = "    http:\n        clients:\n            proxyMode: pregenerated\n            proxyDir: %s\n            groups:\n"
        . "                local:\n                    baseUrl: https://local.test/api\n                    transport: echoTransport\n"
        . "                    interceptors: [tenantInterceptor]\n"
        . "                shared:\n                    baseUrl: http://shared.test\n                    restTemplate: sharedClient\n";

    private string $base = '';

    private function base(): string {
        $this->base = sys_get_temp_dir() . '/winter-boot-' . posix_geteuid() . '/pregen-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/config', 0700, true);
        return $this->base;
    }

    private function cleanup(): void {
        if ($this->base !== '') {
            exec('rm -rf ' . escapeshellarg($this->base));
        }
    }

    /** @return array{0: int, 1: string} */
    private static function cli(array $args): array {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/pregenerate.php');
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        exec($cmd . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testCliWritesProxiesThatAPregeneratedBootLoads(): void {
        $base = $this->base();
        try {
            $out = $base . '/var/http/proxies';
            // The config asks for pregenerated mode elsewhere: the command overrides both.
            file_put_contents($base . '/config/application.yml', "server:\n    port: 0\nwinter:\n    application:\n"
                . "        name: p\n        id: p\n        version: 1.0.0\n" . sprintf(self::GROUPS, $base . '/missing'));
            file_put_contents($base . '/config/logger.yml', "loggers:\n    f:\n        handlers: [ nul ]\nhandlers:\n"
                . "    nul:\n        class: Monolog\\Handler\\NullHandler\n");
            [$code, $text] = self::cli(['--app', self::APP, '-c', $base . '/config', '-o', $out]);
            $this->assertSame(0, $code, $text);
            $this->assertTrue(str_contains($text, '2 HTTP client proxies written to ' . $out), $text);
            $files = glob($out . '/*.php') ?: [];
            $this->assertSame(2, count($files));
            foreach ([$base . '/var', $base . '/var/http', $out] as $d) {
                $this->assertSame('755', sprintf('%o', fileperms($d) & 0777), $d);
            }
            foreach ($files as $f) {
                $this->assertSame('644', sprintf('%o', fileperms($f) & 0777), $f);
            }
            $this->assertFalse(is_dir($base . '/missing'));

            [$r] = AppBoot::run(self::APP, sprintf(self::GROUPS, $out), [
                ['method' => 'GET', 'uri' => '/hc/item', 'headers' => [], 'ip' => '10.0.0.1']]);
            $this->assertSame(200, $r['status'], json_encode($r));
            $this->assertSame('https://local.test/api/v1/items/7', $r['body']['url']);

            mkdir($base . '/empty', 0700);
            $f = AppBoot::failure(self::APP, sprintf(self::GROUPS, $base . '/empty'));
            $this->assertSame('WINTER-HTTPCL-0011', $f['code'], json_encode($f));
            $this->assertTrue(str_contains($f['message'], 'winter-http-proxies.php'), $f['message']);
        } finally {
            $this->cleanup();
        }
    }

    public function testOwnerRule(): void {
        $store = \dev\winterframework\web\client\exchange\ProxyFileStore::class;
        $this->assertTrue($store::ownerAllowed(1000, 1000, 'auto'));
        $this->assertFalse($store::ownerAllowed(0, 1000, 'auto'), 'root-owned: refused when the store may write');
        $this->assertFalse($store::ownerAllowed(0, 1000, 'always'));
        $this->assertTrue($store::ownerAllowed(0, 1000, 'pregenerated'), 'an image built as root');
        $this->assertFalse($store::ownerAllowed(1001, 1000, 'pregenerated'), 'another non-root user: refused');
        $this->assertFalse($store::ownerAllowed(false, 1000, 'pregenerated'));
    }

    public function testCliUsageAndBadInput(): void {
        [$code, $text] = self::cli([]);
        $this->assertSame(2, $code);
        $this->assertTrue(str_contains($text, 'Usage'), $text);
        [$code, $text] = self::cli(['--app', 'No\\Such\\App', '-o', '/tmp/x']);
        $this->assertSame(2, $code, $text);
        [$code, $text] = self::cli(['--app', self::APP, '-o', 'relative/dir']);
        $this->assertSame(1, $code, $text);
        $this->assertTrue(str_contains($text, 'WINTER-HTTPCL-0011'), $text);
    }
}
