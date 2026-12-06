<?php

declare(strict_types=1);

namespace winterBootTests;

use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/**
 * #[Retryable(fallbackMethod)] through a real boot (scan, bean registration,
 * RetryPolicyRegistry::configure()) in a subprocess: a missing fallback
 * stops startup; a valid one, provided by the bean subclass of an abstract
 * base, boots and runs.
 */
final class RetryFallbackBootTest extends TestCase {

    private static function boot(string $app): string {
        $dir = sys_get_temp_dir() . '/wb-retryapp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        file_put_contents($dir . '/application.yml', "server:\n    port: 0\nwinter:\n    application:\n"
            . "        name: retryapp\n        id: retryapp\n        version: 1.0.0\n");
        file_put_contents($dir . '/logger.yml', "loggers:\n    r:\n        handlers: [ nul ]\nhandlers:\n    nul:\n"
            . "        class: Monolog\\Handler\\NullHandler\n");
        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/boot-retryapp.php') . ' '
                . escapeshellarg($app) . ' -c ' . escapeshellarg($dir) . ' 2>&1';
            return (string)shell_exec($cmd);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($dir);
        }
    }

    public function testMissingFallbackMethodStopsStartup(): void {
        $out = self::boot('winterBootTests\\fixtures\\retryapp\\bad\\BadRetryApp');
        if (preg_match('/^BOOTFAIL (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot did not fail: ' . substr($out, -2000));
        }
        $f = json_decode($m[1], true);
        $this->assertSame('WINTER-RETRY-0006', $f['code'], $f['message']);
        $this->assertTrue(str_contains($f['message'], "#[Retryable(fallbackMethod: 'priceLater')] on "
            . 'winterBootTests\\fixtures\\retryapp\\bad\\BadRetryService::price()'), $f['message']);
        $this->assertTrue(str_contains($f['message'], 'has no method priceLater()'), $f['message']);
    }

    public function testFallbackFromBeanSubclassBootsAndRuns(): void {
        $out = self::boot('winterBootTests\\fixtures\\retryapp\\good\\GoodRetryApp');
        if (preg_match('/^BOOTED (.*)$/m', $out, $m) !== 1) {
            throw new AssertionFailed('boot failed: ' . substr($out, -2000));
        }
        $this->assertSame(['result' => 'cached sku-1'], json_decode($m[1], true));
    }
}
