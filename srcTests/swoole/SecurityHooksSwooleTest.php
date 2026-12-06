<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 06 C2 under Swoole: the route attributes are per request (concurrent
 * requests in one worker never see each other's), and a WebSocket handshake
 * carries winter.web.websocket.path.
 */
class SecurityHooksSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    private function run(callable $fn): void {
        $error = null;
        \Swoole\Coroutine\run(function () use ($fn, &$error): void {
            try {
                $fn();
            } catch (\Throwable $e) {
                $error = $e;
            }
        });
        if ($error !== null) {
            throw $error;
        }
    }

    public function testRouteAttributeIsolatedAcrossConcurrentRequests(): void {
        $s = (new FixtureServer('', '', 1, '', '/ctx'))->start();
        try {
            $this->run(function () use ($s): void {
                $results = [];
                $wg = new Coroutine\WaitGroup();
                $calls = [
                    'slow' => '/ctx//probe/route/slow/a?sleep=0.3',
                    'fast' => '/ctx/probe/route/fast/b/?sleep=0.02',
                ];
                foreach ($calls as $name => $path) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $name, $path, &$results, $wg): void {
                        $c = new Client('127.0.0.1', $s->port);
                        $c->set(['timeout' => 5]);
                        $c->get($path);
                        $results[$name] = [$c->statusCode, json_decode((string)$c->body, true),
                            $c->headers['x-routing-path'] ?? null, microtime(true)];
                        $c->close();
                        $wg->done();
                    });
                    Coroutine::sleep(0.05);
                }
                $wg->wait(10);
                $this->check($results['slow'][0] === 200 && $results['fast'][0] === 200, json_encode($results) . $s->log());
                $this->check($results['fast'][3] < $results['slow'][3], 'the requests interleaved in the worker');
                $this->check($results['slow'][1] === ['route' => '/probe/route/slow/id', 'path' => '/probe/route/slow/a'],
                    'slow sees its own route: ' . json_encode($results['slow']));
                $this->check($results['fast'][1] === ['route' => '/probe/route/fast/id', 'path' => '/probe/route/fast/b'],
                    'fast sees its own route: ' . json_encode($results['fast']));
                // Ordinary interceptors still match the raw URI (with "/ctx"), so "^\/probe" did not run here.
                $this->check($results['slow'][2] === null, 'raw-URI interceptor matching unchanged');
            });
        } finally {
            $s->stop();
        }
    }

    public function testHandshakeReceivesWebSocketPathAttribute(): void {
        $s = (new FixtureServer())->start();
        try {
            $this->run(function () use ($s): void {
                $c = new Client('127.0.0.1', $s->port);
                $c->set(['timeout' => 5]);
                $c->setCookies(['user' => 'alice']);
                $this->check($c->upgrade('/ws//secure/echo?x=1') && $c->statusCode === 101, 'upgrade: ' . $c->statusCode);
                $this->check(($c->headers['x-ws-path'] ?? '') === '/ws/secure/echo', 'handshake path: '
                    . json_encode($c->headers));
                $this->check(($c->headers['x-routing-path'] ?? '') === '/ws/secure/echo', 'routing path');
                $this->check(($c->headers['x-route'] ?? '') === 'none', 'a handshake has no request mapping');
                $c->close();
            });
            $plain = $s->http('GET', '/hello');
            $this->check($plain['body'] === 'hello', 'plain route');
            $this->check(($plain['headers']['x-ws-path'] ?? '') === 'unset', 'no handshake attribute on HTTP');
            $this->check(($plain['headers']['x-route'] ?? '') === '/hello', 'HTTP route attribute: '
                . json_encode($plain['headers']));
        } finally {
            $s->stop();
        }
    }
}
