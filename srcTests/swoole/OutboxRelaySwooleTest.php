<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\swoole\support\FixtureServer;

/**
 * Doc 11: the relay process delivers committed outbox rows on a running
 * server, and a rolled-back publish is never delivered.
 */
class OutboxRelaySwooleTest {

    private const APP = 'winterBootTests\\fixtures\\eventsapp\\EventsApp';

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testRelayProcessDeliversCommittedRows(): void {
        $db = sys_get_temp_dir() . '/wb-relay-' . getmypid() . '.sqlite';
        @unlink($db);
        $yml = "    events:\n        outbox:\n            enabled: true\n        relay:\n            pollIntervalMs: 100\n"
            . "datasource:\n    -   name: db\n        isPrimary: true\n        url: \"sqlite:$db\"\n"
            . "        driverClass: dev\\winterframework\\pdbc\\pdo\\PdoDataSource\n";
        $s = (new FixtureServer('', $yml, 2, self::APP))->start();
        try {
            $this->check($s->http('POST', '/setup')['status'] === 200, 'setup' . "\n" . $s->log());
            $this->check($s->http('POST', '/orders?id=1')['status'] === 200, 'order 1');
            $this->check($s->http('POST', '/orders?id=2&fail=1')['status'] === 200, 'order 2');
            $rows = [];
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $rows = json_decode($s->http('GET', '/rows')['body'], true);
                if (($rows['outbox'][0][1] ?? '') === 'COMPLETED') {
                    break;
                }
                usleep(100000);
            }
            $this->check(count($rows['outbox'] ?? []) === 1 && $rows['outbox'][0][1] === 'COMPLETED' && $rows['outbox'][0][2] === 1,
                'relay delivered the committed row once: ' . json_encode($rows) . "\n" . substr($s->log(), -2000));
            $this->check(str_contains($s->log(), 'Outbox relay relay-1 started'), 'relay process started');
            $s->signal(SIGTERM);
            $deadline = microtime(true) + 5;
            while (!str_contains($s->log(), 'Outbox relay relay-1 stopped') && microtime(true) < $deadline) {
                usleep(50000);
            }
            $this->check(str_contains($s->log(), 'Outbox relay relay-1 stopped'), 'graceful stop: ' . substr($s->log(), -1500));
        } finally {
            $s->stop();
            @unlink($db);
        }
    }
}
