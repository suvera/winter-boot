<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Design 04 end to end in the booted fixture app: #[Retryable] and
 * #[Retryable(fallbackMethod)] on a service, the injected RetryTemplate, a discovered
 * RetryListener, and #[ConcurrencyLimit] answering 503 + Retry-After.
 */
class ResilienceSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    private function get(FixtureServer $s, string $path): array {
        $out = [];
        Coroutine\run(function () use ($s, $path, &$out): void {
            $c = new Client('127.0.0.1', $s->port);
            $c->set(['timeout' => 10]);
            $c->get($path);
            $out = [$c->statusCode, json_decode((string)$c->body, true), $c->headers ?? [], (string)$c->body];
            $c->close();
        });
        return $out;
    }

    public function testRetryRecoverTemplateAndListenerInBootedApp(): void {
        $s = (new FixtureServer())->start();
        try {
            [$st, $body] = $this->get($s, '/rz/retry/a/2');
            $this->check($st === 200, "status $st\n" . $s->log());
            $this->check(($body['result'] ?? null) === 'ok after 3', json_encode($body));
            $this->check(($body['listener']['winterBootTests\fixtures\webapp\ResilienceService::flaky'] ?? 0) === 2,
                'listener saw 2 retries: ' . json_encode($body));

            [$st, $body] = $this->get($s, '/rz/retry/b/9');
            $this->check($st === 200 && ($body['result'] ?? null) === 'recovered b', json_encode($body));
            $this->check(($body['attempts'] ?? 0) === 3, 'exhausted after 3: ' . json_encode($body));

            [$st, $body] = $this->get($s, '/rz/template');
            $this->check($st === 200 && ($body['result'] ?? null) === 'attempt 2', json_encode($body) . "\n" . $s->log());
            $this->check(($body['listener'] ?? 0) === 1, 'the injected template uses discovered listeners: ' . json_encode($body));
            $this->check(!str_contains($s->log(), 'ERROR'), "no ERROR lines for retried attempts\n" . $s->log());
        } finally {
            $s->stop();
        }
    }

    public function testConcurrencyLimitAnswers503WithRetryAfter(): void {
        $s = (new FixtureServer("        hook_flags: SWOOLE_HOOK_ALL"))->start();
        try {
            $results = [];
            Coroutine\run(function () use ($s, &$results): void {
                $wg = new Coroutine\WaitGroup();
                for ($i = 0; $i < 4; $i++) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $i, &$results, $wg): void {
                        try {
                            $c = new Client('127.0.0.1', $s->port);
                            $c->set(['timeout' => 10]);
                            $c->get('/rz/limited');
                            $results[$i] = [$c->statusCode, $c->headers['retry-after'] ?? null, (string)$c->body];
                            $c->close();
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait(15);
            });
            $ok = array_filter($results, fn($r) => $r[0] === 200);
            $rejected = array_filter($results, fn($r) => $r[0] === 503);
            $this->check(count($ok) === 1 && count($rejected) === 3, json_encode($results) . "\n" . $s->log());
            foreach ($rejected as [, $retryAfter, $body]) {
                $this->check($retryAfter === '1', 'Retry-After: ' . json_encode($retryAfter));
                $this->check(str_contains($body, 'Service temporarily overloaded'), $body);
                $this->check(!str_contains($body, 'rz-limited'), 'limiter name leaked: ' . $body);
            }
            $log = $s->log();
            // Monolog's loop detector may drop concurrent records, so at least one line.
            $this->check(substr_count($log, 'answered 503 (' . 'dev\\winterframework\\resilience\\concurrent\\ConcurrencyLimitExceededException)') >= 1,
                "INFO rejection line\n" . $log);
            $this->check(!str_contains($log, 'ConcurrencyLimitExceededException:'), "no stack trace\n" . $log);
            // The permit is free again.
            [$st] = $this->get($s, '/rz/limited');
            $this->check($st === 200, 'permit released: ' . $st);
        } finally {
            $s->stop();
        }
    }

    public function testRealYamlKillSwitchAndLimitOverride(): void {
        $yaml = "    resilience:\n"
            . "        retry:\n"
            . "            enabled: false\n"
            . "            maxAttemptsCap: 10\n"
            . "            default:\n"
            . "                noRetryOn: [\\DomainException]\n"
            . "            policies:\n"
            . "                fixture:\n"
            . "                    maxAttempts: 4\n"
            . "                    retryOn: [dev\\winterframework\\util\\concurrent\\LockException, \\RuntimeException]\n"
            . "        concurrencyLimit:\n"
            . "            limits:\n"
            . "                rz-limited: 2\n";
        $s = (new FixtureServer("        hook_flags: SWOOLE_HOOK_ALL", $yaml))->start();
        try {
            [$st, , , $raw] = $this->get($s, '/rz/retry/k/1');
            $this->check($st === 500, "retries off: one attempt, no recover, got $st $raw\n" . $s->log());

            $results = [];
            Coroutine\run(function () use ($s, &$results): void {
                $wg = new Coroutine\WaitGroup();
                for ($i = 0; $i < 4; $i++) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $i, &$results, $wg): void {
                        try {
                            $c = new Client('127.0.0.1', $s->port);
                            $c->set(['timeout' => 10]);
                            $c->get('/rz/limited');
                            $results[$i] = $c->statusCode;
                            $c->close();
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait(15);
            });
            sort($results);
            $this->check($results === [200, 200, 503, 503], 'limits.rz-limited: 2 overrides the attribute: ' . json_encode($results));
        } finally {
            $s->stop();
        }
    }

    public function testInvalidYamlFailsBoot(): void {
        $yaml = "    resilience:\n        retry:\n            policies:\n                bad:\n                    retryOn: [\\TypeError]\n";
        $s = new FixtureServer('', $yaml);
        $failed = false;
        $log = '';
        try {
            $s->start(8.0);
        } catch (\Throwable $e) {
            $failed = true;
            $log = $e->getMessage();
        } finally {
            $log .= $s->log();
            $s->stop();
        }
        $this->check($failed, 'boot must fail');
        $this->check(str_contains($log, 'can never be retried'), "names the reason\n" . $log);
    }
}
