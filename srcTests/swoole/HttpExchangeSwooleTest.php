<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 08 §8 on a real server: client calls inside request coroutines never
 * block the worker (hook_flags 0), and proxies are generated once in the
 * master, not again when workers reload.
 */
class HttpExchangeSwooleTest {
    private const APP = 'winterBootTests\\fixtures\\httpclientswooleapp\\HttpClientSwooleApp';

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    private function server(string $proxyDir): FixtureServer {
        // The client calls this same server, so the port is chosen first.
        $port = FixtureServer::freePort();
        $yaml = "    http:\n        clients:\n            proxyDir: $proxyDir\n            groups:\n"
            . "                self:\n                    baseUrl: http://127.0.0.1:$port\n                    timeout: 10\n";
        return new FixtureServer('        hook_flags: 0', $yaml, 2, self::APP, '/', $port);
    }

    public function testCallsInsideCoroutineDoNotBlockWorker(): void {
        $dir = sys_get_temp_dir() . '/winter-boot-' . posix_geteuid() . '/hcs-' . bin2hex(random_bytes(4));
        $s = $this->server($dir)->start();
        try {
            $r = $s->http('GET', '/hcs/fan?n=20');
            $body = json_decode($r['body'], true);
            $this->check($r['status'] === 200, 'status ' . $r['status'] . ' ' . $r['body'] . "\n" . $s->log());
            $this->check($body['ok'] === 20, 'calls: ' . json_encode($body));
            // 20 calls of 0.3 s each: about one delay when concurrent, 6 s when serial.
            $this->check($body['elapsed'] < 2.0, 'calls were serialised: ' . $body['elapsed'] . ' s');
        } finally {
            $s->stop();
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testProxyLoadedInMasterNotRegeneratedOnReload(): void {
        $dir = sys_get_temp_dir() . '/winter-boot-' . posix_geteuid() . '/hcs-' . bin2hex(random_bytes(4));
        $s = $this->server($dir)->start();
        try {
            $files = glob($dir . '/*.php') ?: [];
            $this->check(count($files) === 1, 'one proxy file expected: ' . json_encode($files) . "\n" . $s->log());
            $mtime = filemtime($files[0]);
            $ino = fileinode($files[0]);
            $before = json_decode($s->http('GET', '/hcs/fan?n=2')['body'], true);
            sleep(1);
            $s->signal(SIGUSR1);
            $deadline = microtime(true) + 10;
            $after = null;
            while (microtime(true) < $deadline) {
                usleep(300000);
                $after = json_decode($s->http('GET', '/hcs/fan?n=2')['body'], true);
                if (($after['pid'] ?? 0) !== ($before['pid'] ?? 0) && ($after['ok'] ?? 0) === 2) {
                    break;
                }
            }
            $this->check(($after['ok'] ?? 0) === 2, 'client works after reload: ' . json_encode($after));
            $this->check(($after['pid'] ?? 0) !== ($before['pid'] ?? 0), 'workers were not reloaded');
            clearstatcache();
            $this->check((glob($dir . '/*.php') ?: []) === $files, 'proxy files changed on reload');
            $this->check(filemtime($files[0]) === $mtime && fileinode($files[0]) === $ino, 'proxy rewritten on reload');
            $this->check(substr_count($s->log(), 'HTTP client ') >= 1, 'boot log line missing');
        } finally {
            $s->stop();
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
