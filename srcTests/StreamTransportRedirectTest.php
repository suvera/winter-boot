<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\web\client\DefaultRestClientTransport;
use ReflectionMethod;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/**
 * Doc 06 C7 (README P9): no transport engine follows a redirect, so custom
 * headers (Authorization) are never re-sent to the redirect target.
 */
final class StreamTransportRedirectTest extends TestCase {
    /** @var resource[] */
    private array $procs = [];
    private string $dir;

    private function listener(?string $redirectTo = null): int {
        $portFile = $this->dir . '/port-' . count($this->procs);
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/redirect/listener.php', $portFile, $this->dir . '/target.log',
                ...($redirectTo === null ? [] : [$redirectTo])],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        $this->procs[] = $proc;
        for ($i = 0; $i < 100 && !is_file($portFile); $i++) {
            usleep(20000);
        }
        $port = (int)@file_get_contents($portFile);
        if ($port <= 0) {
            throw new AssertionFailed('listener did not start');
        }
        return $port;
    }

    private function stop(): void {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        $this->procs = [];
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    /** @return array{status: int, headers: array, body: string, target: string} */
    private function call(string $engine): array {
        $this->dir = sys_get_temp_dir() . '/wb-redirect-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        try {
            $target = $this->listener();
            $origin = $this->listener('http://127.0.0.1:' . $target . '/stolen');
            $m = new ReflectionMethod(DefaultRestClientTransport::class, $engine);
            $out = $m->invoke(new DefaultRestClientTransport(), 'GET', 'http://127.0.0.1:' . $origin . '/start',
                ['Authorization' => 'Bearer secret-token', 'X-Custom' => 'v'], null, 5.0, 2.0);
            usleep(100000);
            $out['target'] = (string)@file_get_contents($this->dir . '/target.log');
            return $out;
        } finally {
            $this->stop();
        }
    }

    public function testStreamFallbackDoesNotFollowRedirect(): void {
        $out = $this->call('requestViaStream');
        $this->assertSame('', $out['target'], 'the redirect target received nothing');
        $this->assertFalse(str_contains($out['target'], 'secret-token'));
    }

    public function testRedirectStatusReturnedToCaller(): void {
        $out = $this->call('requestViaStream');
        $this->assertSame(302, $out['status']);
        $this->assertSame('moved', $out['body']);
        $this->assertTrue(str_contains($out['headers']['Location'][0] ?? '', '/stolen'), json_encode($out['headers']));
    }

    public function testCurlEngineDoesNotFollowRedirect(): void {
        if (!function_exists('curl_init')) {
            return; // skipped without cURL
        }
        $out = $this->call('requestViaCurl');
        $this->assertSame(302, $out['status']);
        $this->assertSame('', $out['target']);
    }
}
