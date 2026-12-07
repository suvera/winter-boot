<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\fixtures\webapp\ProblemFixtureApp;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Problem details under real Swoole concurrency (2.4+): the singleton
 * error controller and a customizer that yields never mix one request's
 * problem with another's.
 */
class ProblemDetailsSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testConcurrentErrorsDoNotCrossTalk(): void {
        $s = (new FixtureServer(
            "        hook_flags: SWOOLE_HOOK_ALL",
            "    web:\n        problemdetails:\n            enabled: true\n            typeBaseUri: \"urn:wb:problem:\""
        ))->start();
        try {
            $results = [];
            Coroutine\run(function () use ($s, &$results): void {
                $wg = new Coroutine\WaitGroup();
                for ($i = 1; $i <= 50; $i++) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $i, &$results, $wg): void {
                        try {
                            $c = new Client('127.0.0.1', $s->port);
                            $c->set(['timeout' => 10]);
                            $c->get('/pdx/' . $i);
                            $results[$i] = [$c->statusCode, $c->headers['content-type'] ?? '', json_decode((string)$c->body, true)];
                            $c->close();
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait(30);
            });
            $this->check(count($results) === 50, 'all 50 answered: ' . count($results) . "\n" . $s->log());
            foreach ($results as $i => [$status, $type, $body]) {
                $this->check($status === 409, "request $i: status $status " . json_encode($body) . "\n" . $s->log());
                $this->check($type === 'application/problem+json', "request $i: content type $type");
                $this->check(($body['n'] ?? null) === $i, "request $i: n " . json_encode($body));
                $this->check(($body['instance'] ?? null) === '/pdx/' . $i, "request $i: instance " . json_encode($body));
                $this->check(($body['seenPath'] ?? null) === '/pdx/' . $i, "request $i: customizer saw " . json_encode($body));
            }
        } finally {
            $s->stop();
        }
    }

    /** @return array{0: int, 1: string, 2: mixed} status, content type, decoded body */
    private function get(FixtureServer $s, string $path): array {
        $out = [];
        Coroutine\run(function () use ($s, $path, &$out): void {
            $c = new Client('127.0.0.1', $s->port);
            $c->set(['timeout' => 10]);
            $c->get($path);
            $out = [$c->statusCode, $c->headers['content-type'] ?? '', json_decode((string)$c->body, true)];
            $c->close();
        });
        return $out;
    }

    /** Booted by the real builder without the flag: the legacy body, customizer bean unused. */
    public function testDefaultBootKeepsLegacyFormat(): void {
        $s = (new FixtureServer())->start();
        try {
            [$status, $type, $body] = $this->get($s, '/pdx/7');
            $this->check($status === 409, "status $status\n" . $s->log());
            $this->check($type === 'application/json', "content type $type");
            $this->check(array_keys($body) === ['timestamp', 'status', 'message', 'error', 'code'], json_encode($body));
            $this->check($body['error'] === 'Conflict' && $body['status'] === 409, json_encode($body));
            $this->check($body['code'] === 'WINTER-APP-0000', json_encode($body));
            $this->check(!str_contains($s->log(), 'Error responses: application/problem+json'), 'no problem boot line');
        } finally {
            $s->stop();
        }
    }

    /** winter.web.error.includeCode: false restores the pre-2.4 legacy body in a real boot (2.4+). */
    public function testIncludeCodeOptOutInRealBoot(): void {
        $s = (new FixtureServer('', "    web:\n        error:\n            includeCode: false"))->start();
        try {
            [$status, , $body] = $this->get($s, '/pdx/7');
            $this->check($status === 409, "status $status\n" . $s->log());
            $this->check(array_keys($body) === ['timestamp', 'status', 'message', 'error'], json_encode($body));
        } finally {
            $s->stop();
        }
    }

    /** The documented subclass path: an app errorController bean extending ProblemDetailErrorController. */
    public function testSubclassErrorControllerBean(): void {
        $s = (new FixtureServer(
            '',
            "    web:\n        problemdetails:\n            enabled: true",
            1,
            ProblemFixtureApp::class
        ))->start();
        try {
            [$status, $type, $body] = $this->get($s, '/pdx/7');
            $this->check($status === 409, "status $status " . json_encode($body) . "\n" . $s->log());
            $this->check($type === 'application/problem+json', "content type $type");
            $this->check(($body['service'] ?? null) === 'fixture', 'override used: ' . json_encode($body));
            $this->check(($body['n'] ?? null) === 7 && ($body['seenPath'] ?? null) === '/pdx/7', json_encode($body));
            [$status, , $body] = $this->get($s, '/no/such/route');
            $this->check($status === 404 && ($body['service'] ?? null) === 'fixture'
                && ($body['detail'] ?? null) === 'No endpoint for GET /no/such/route', json_encode($body));
            $this->check(str_contains($s->log(), 'Error responses: application/problem+json (typeBaseUri=about:blank)'),
                "boot line\n" . $s->log());
        } finally {
            $s->stop();
        }
    }
}
