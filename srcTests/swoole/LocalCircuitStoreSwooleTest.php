<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use dev\winterframework\resilience\circuitbreaker\CircuitConfig;
use dev\winterframework\resilience\circuitbreaker\CircuitState;
use dev\winterframework\resilience\circuitbreaker\LocalCircuitStateStore;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;
use Swoole\Process;

/**
 * Doc 07 §6.5 and §12: the per-pod breaker store is shared by every process
 * of the pod. Many processes race to move one breaker: each version has
 * exactly one winner, and its details are always the ones published.
 */
class LocalCircuitStoreSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testTransitionCasSingleWinnerAcrossProcesses(): void {
        $c = new CircuitConfig('race', halfOpenCalls: 3);
        $store = new LocalCircuitStateStore(8);   // created before fork, like the master at boot
        $store->register($c);
        $wins = new Atomic(0);
        $children = [];
        for ($p = 0; $p < 8; $p++) {
            $proc = new Process(function () use ($store, $c, $wins): void {
                for ($i = 0; $i < 2000; $i++) {
                    $s = $store->snapshot($c, 1000);
                    $to = $s->state === CircuitState::OPEN ? CircuitState::HALF_OPEN : CircuitState::OPEN;
                    if ($s->published && $store->transition($c, $s->version, $to, 1000)) {
                        $wins->add(1);
                    }
                }
            }, false, 0, false);
            $proc->start();
            $children[] = $proc;
        }
        foreach ($children as $_) {
            Process::wait(true);
        }
        $s = $store->snapshot($c, 1000);
        $this->check($s->version === $wins->get(), 'one winner per version: version ' . $s->version . ', wins ' . $wins->get());
        $this->check($s->published, 'the final version is published');
        $this->check($s->version > 100, 'the processes did race: ' . $s->version);
    }

    public function testCountsAreSharedAndBucketsRotate(): void {
        $c = new CircuitConfig('counts', windowSeconds: 10);   // 1 s buckets
        $store = new LocalCircuitStateStore(8);
        $store->register($c);
        $children = [];
        for ($p = 0; $p < 4; $p++) {
            $proc = new Process(function () use ($store, $c): void {
                for ($i = 0; $i < 250; $i++) {
                    $store->record($c, 0, false, 5_000, 1, $i % 5 === 0 ? 1 : 0, 0);
                }
            }, false, 0, false);
            $proc->start();
            $children[] = $proc;
        }
        foreach ($children as $_) {
            Process::wait(true);
        }
        $s = $store->snapshot($c, 5_000);
        $this->check($s->calls === 1000 && $s->failures === 200, 'shared counts: ' . $s->calls . '/' . $s->failures);
        $store->record($c, 0, false, 9_000, 1, 1, 0);
        $this->check($store->snapshot($c, 9_500)->calls === 1001, 'two buckets in the window');
        $this->check($store->snapshot($c, 15_500)->calls === 1, 'the 5 s bucket left the 10 s window');
        $store->record($c, 0, false, 15_000, 1, 0, 0);   // bucket 15 reuses slot 5: reset, not added
        $this->check($store->snapshot($c, 15_500)->calls === 2, 'a reused slot starts at zero');
    }

    public function testRealServerWorkersShareOneBreaker(): void {
        $yml = "    resilience:\n        circuitbreaker:\n            store: local\n";
        // Round robin: each request goes to the next worker, whichever is idle.
        $s = (new FixtureServer('        dispatch_mode: 1', $yml, 2, 'winterBootTests\\fixtures\\breakerapp\\BreakerApp'))->start();
        try {
            $out = [];
            $states = [];
            Coroutine\run(function () use ($s, &$out, &$states): void {
                $get = static function (string $uri) use ($s): array {
                    $c = new Client('127.0.0.1', $s->port);
                    $c->set(['timeout' => 10, 'keep_alive' => false]);
                    $c->get($uri);
                    $r = [$c->statusCode, json_decode((string)$c->body, true)];
                    $c->close();
                    return $r;
                };
                foreach (['/cb/charge?fail=1', '/cb/charge?fail=1', '/cb/charge?fail=0'] as $uri) {
                    $out[] = $get($uri)[0];
                }
                // Ask until both workers answered (the second may still be starting), at most 50 times.
                for ($i = 0; $i < 50 && count(array_unique(array_column($states, 'pid'))) < 2; $i++) {
                    [$status, $body] = $get('/cb/state');
                    $states[] = $body + ['status' => $status];
                    Coroutine::sleep(0.05);
                }
            });
            $this->check($out === [500, 500, 503], 'opened after two failures: ' . json_encode($out) . "\n" . $s->log());
            $this->check(count(array_unique(array_column($states, 'pid'))) === 2, 'both workers answered: ' . json_encode($states));
            $this->check(array_unique(array_column($states, 'pay')) === ['OPEN'], 'every worker sees it open: ' . json_encode($states));
            $this->check(str_contains($s->log(), "Circuit 'pay' CLOSED -> OPEN"), "transition logged\n" . $s->log());
            $this->check(!str_contains($s->log(), 'Stack trace'), "no stack trace for a 503 rejection\n" . $s->log());
        } finally {
            $s->stop();
        }
    }
}
