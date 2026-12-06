<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Validation under real Swoole concurrency (2.4+): custom constraints that
 * yield inside one worker never mix up violations between requests, on the
 * dispatcher path and through one shared #[Validated] interceptor.
 */
class ValidationSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    private function server(): FixtureServer {
        // Lands inside the server.swoole block.
        return (new FixtureServer("        hook_flags: SWOOLE_HOOK_ALL"))->start();
    }

    /**
     * Fires $n concurrent POSTs and returns [status, decoded body] by index.
     *
     * @param callable(int): array{0: string, 1: string} $request path and body by index
     * @return array<int, array{0: int, 1: mixed}>
     */
    private function concurrent(FixtureServer $s, int $n, callable $request): array {
        $results = [];
        Coroutine\run(function () use ($s, $n, $request, &$results): void {
            $wg = new Coroutine\WaitGroup();
            for ($i = 0; $i < $n; $i++) {
                $wg->add();
                Coroutine::create(function () use ($s, $i, $request, &$results, $wg): void {
                    try {
                        [$path, $body, $type] = $request($i);
                        $c = new Client('127.0.0.1', $s->port);
                        $c->set(['timeout' => 10]);
                        $c->setHeaders(['Content-Type' => $type]);
                        $c->post($path, $body);
                        $results[$i] = [$c->statusCode, json_decode((string)$c->body, true)];
                        $c->close();
                    } finally {
                        $wg->done();
                    }
                });
            }
            $wg->wait(30);
        });
        return $results;
    }

    public function testConcurrentRequestsDoNotShareViolations(): void {
        $s = $this->server();
        try {
            $results = $this->concurrent($s, 50, fn(int $i) => [
                '/val/signup',
                json_encode(['username' => ($i % 2 === 0 ? 'good' : 'bad') . $i]),
                'application/json',
            ]);
            $this->check(count($results) === 50, 'all 50 answered: ' . count($results) . "\n" . $s->log());
            foreach ($results as $i => [$status, $body]) {
                if ($i % 2 === 0) {
                    $this->check($status === 200 && $body === ['username' => 'good' . $i],
                        "request $i: " . $status . ' ' . json_encode($body));
                } else {
                    $this->check($status === 400, "request $i: expected 400, got $status");
                    $this->check(($body['errors'] ?? null) === [
                        ['field' => 'username', 'in' => 'body', 'code' => 'SlowAvailable', 'message' => 'is not available'],
                    ], "request $i: " . json_encode($body));
                    $this->check(!str_contains(json_encode($body), 'bad' . $i), 'value never echoed');
                }
            }
        } finally {
            $s->stop();
        }
    }

    public function testConcurrentValidatedCallsShareInterceptor(): void {
        $s = $this->server();
        try {
            $results = $this->concurrent($s, 20, fn(int $i) => [
                '/val/greet',
                http_build_query(['name' => ($i % 2 === 0 ? 'ok' : 'bad') . $i]),
                'application/x-www-form-urlencoded',
            ]);
            $this->check(count($results) === 20, 'all 20 answered: ' . count($results) . "\n" . $s->log());
            foreach ($results as $i => [$status, $body]) {
                if ($i % 2 === 0) {
                    $this->check($status === 200 && $body === ['name' => 'ok' . $i], "call $i: $status " . json_encode($body));
                } else {
                    $this->check($status === 400, "call $i: expected 400, got $status " . json_encode($body));
                    $this->check(($body['errors'][0]['field'] ?? '') === 'name'
                        && $body['errors'][0]['in'] === 'param'
                        && $body['errors'][0]['code'] === 'SlowAvailable', "call $i: " . json_encode($body));
                }
            }
        } finally {
            $s->stop();
        }
    }
}
