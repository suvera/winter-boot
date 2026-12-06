<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\ratelimit\store\LocalRateLimitStore;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use Swoole\Process;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 07 §6.4 and §12: the local store is shared by every process of a pod.
 * Table::incr is atomic across processes, and a real two-worker server
 * enforces one limit across both workers.
 */
class RateLimitSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testCrossProcessAtomicCounting(): void {
        // Created before fork, like the master does at boot.
        $store = new LocalRateLimitStore(1000);
        $spec = new RateLimitSpec('shared', 1000, 3600);
        $allowed = new Atomic(0);
        $children = [];
        for ($p = 0; $p < 4; $p++) {
            $proc = new Process(function () use ($store, $spec, $allowed): void {
                for ($i = 0; $i < 500; $i++) {
                    if ($store->acquire($spec, 'one-key', 1)->allowed) {
                        $allowed->add(1);
                    }
                }
            }, false, 0, false);
            $proc->start();
            $children[] = $proc;
        }
        foreach ($children as $_) {
            Process::wait(true);
        }
        $this->check($allowed->get() === 1000, 'expected exactly 1000 of 2000 allowed, got ' . $allowed->get());
    }

    private static function raw(int $port, string $headers): string {
        $c = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $err, 5);
        fwrite($c, "GET /rl/ping HTTP/1.1\r\nHost: x\r\n" . $headers . "Connection: close\r\n\r\n");
        $out = (string)stream_get_contents($c);
        fclose($c);
        return $out;
    }

    public function testRepeatedForwardedForLinesAreReadTogether(): void {
        // A trusted proxy that adds its own X-Forwarded-For line after the client's forged one:
        // the client is the proxy's value, whatever the forged line says.
        $yml = "    resilience:\n        ratelimit:\n            store: local\n    web:\n        trustedProxies: [ 127.0.0.0/8 ]\n";
        $s = (new FixtureServer('', $yml, 1, 'winterBootTests\\fixtures\\ratelimitapp\\RateLimitApp'))->start();
        try {
            $codes = [];
            foreach (['1.1.1.1', '2.2.2.2', '3.3.3.3'] as $forged) {
                $resp = self::raw($s->port, "X-Forwarded-For: $forged\r\nX-Forwarded-For: 203.0.113.9\r\n");
                $codes[] = (int)substr($resp, 9, 3);
            }
            $this->check($codes === [200, 200, 429], 'one client, whatever the forged first line: ' . json_encode($codes)
                . "\n" . $s->log());
        } finally {
            $s->stop();
        }
    }

    public function testRealServerSharesTheLimitAcrossWorkers(): void {
        $yml = "    resilience:\n        ratelimit:\n            store: local\n";
        $s = (new FixtureServer('', $yml, 2, 'winterBootTests\\fixtures\\ratelimitapp\\RateLimitApp'))->start();
        try {
            $statuses = [];
            Coroutine\run(function () use ($s, &$statuses): void {
                // Until both workers have answered (the second may still be starting), at most 60 requests.
                for ($i = 0; $i < 60 && ($i < 4 || count(array_unique(array_column($statuses, 2))) < 2); $i++) {
                    // A new connection each time: the requests are spread over both workers.
                    $c = new Client('127.0.0.1', $s->port);
                    $c->set(['timeout' => 10, 'keep_alive' => false]);
                    $c->get('/rl/ping');
                    $statuses[] = [$c->statusCode, $c->headers['retry-after'] ?? null, (int)($c->headers['x-worker-pid'] ?? 0)];
                    $c->close();
                    Coroutine::sleep(0.02);
                }
            });
            $codes = array_column($statuses, 0);
            $this->check(array_slice($codes, 0, 2) === [200, 200] && array_unique(array_slice($codes, 2)) === [429],
                'one limit of 2 for the whole pod: ' . json_encode($statuses) . "\n" . $s->log());
            $this->check((int)$statuses[2][1] >= 1, 'Retry-After on the 429');
            $this->check(str_contains($s->log(), 'Rate limits: '), "boot summary logged\n" . $s->log());
            $this->check(str_contains($s->log(), "answered 429 (rate limit '"), "one INFO line per 429\n" . $s->log());
            $this->check(!str_contains($s->log(), 'Stack trace') && !str_contains($s->log(), '[ERROR]'),
                "no stack trace or ERROR for a 429\n" . $s->log());
            $this->check(count(array_unique(array_column($statuses, 2))) === 2 && !in_array(0, array_column($statuses, 2), true),
                'both workers answered, and the one that did not count the 2 allowed calls still refused: ' . json_encode($statuses));
        } finally {
            $s->stop();
        }
    }

    public function testSheddingOnARealServer(): void {
        // Two workers with hooks: the CPU value is created in the master, worker 0 samples it,
        // and ordinary traffic is served while the pod is idle.
        $yml = "    resilience:\n        ratelimit:\n            store: local\n        shedding:\n            enabled: true\n";
        $s = (new FixtureServer('        hook_flags: SWOOLE_HOOK_ALL', $yml, 2, 'winterBootTests\\fixtures\\ratelimitapp\\RateLimitApp'))->start();
        try {
            $codes = [];
            Coroutine\run(function () use ($s, &$codes): void {
                for ($i = 0; $i < 10; $i++) {
                    $c = new Client('127.0.0.1', $s->port);
                    $c->set(['timeout' => 10, 'keep_alive' => false]);
                    $c->get('/rl/free');
                    $codes[] = $c->statusCode;
                    $c->close();
                    Coroutine::sleep(0.1);   // > 250 ms in all: worker 0's sampler has run
                }
            });
            $this->check(array_unique($codes) === [200], 'served while idle: ' . json_encode($codes) . "\n" . $s->log());
            $this->check(str_contains($s->log(), 'Load shedding on: cpu > 800'), "boot summary\n" . $s->log());
            $this->check(!str_contains($s->log(), 'CPU sampling failed') && !str_contains($s->log(), '[ERROR]'),
                "no sampler error\n" . $s->log());
        } finally {
            $s->stop();
        }
    }
}
