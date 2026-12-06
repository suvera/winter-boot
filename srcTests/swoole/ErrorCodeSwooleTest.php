<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 15 slice A in the booted fixture app: an application enum in its own
 * file carrying #[ErrorCodes] is scanned without upsetting bean processing,
 * registered at boot step 11.4a, and workers see a frozen catalog.
 */
class ErrorCodeSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testAppEnumRegisteredAndCatalogFrozenInWorkers(): void {
        $s = (new FixtureServer())->start();
        try {
            $out = [];
            Coroutine\run(function () use ($s, &$out): void {
                $c = new Client('127.0.0.1', $s->port);
                $c->set(['timeout' => 10]);
                $c->get('/ec/catalog');
                $out = [$c->statusCode, json_decode((string)$c->body, true)];
                $c->close();
            });
            [$st, $body] = $out;
            $this->check($st === 200, "status $st\n" . $s->log());
            $this->check($body === ['frozen' => true, 'app' => true, 'core' => true], json_encode($body) . "\n" . $s->log());
        } finally {
            $s->stop();
        }
    }
}
