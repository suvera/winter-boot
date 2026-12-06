<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\swoole\support\FixtureServer;

/**
 * A header line sent twice reaches SwooleRequest as a list. Before 2.4 that
 * threw a TypeError in the worker and the client got no response.
 */
class RequestHeadersSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testRepeatedHeaderLinesDoNotFailTheRequest(): void {
        $s = (new FixtureServer())->start();
        try {
            $c = stream_socket_client('tcp://127.0.0.1:' . $s->port, $errno, $err, 5);
            fwrite($c, "GET /hello HTTP/1.1\r\nHost: x\r\nX-Trace: a\r\nX-Trace: b\r\nConnection: close\r\n\r\n");
            $resp = (string)stream_get_contents($c);
            fclose($c);
            $this->check(str_starts_with($resp, 'HTTP/1.1 200'), "status line: " . substr($resp, 0, 40) . "\n" . $s->log());
            $this->check(!str_contains($s->log(), 'TypeError'), $s->log());
        } finally {
            $s->stop();
        }
    }
}
