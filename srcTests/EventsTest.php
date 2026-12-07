<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\event\EventCodec;
use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\stereotype\event\EventListener;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\event\outbox\OutboxStore;
use dev\winterframework\pdbc\datasource\DataSourceConfig;
use dev\winterframework\pdbc\pdo\PdoDataSource;
use dev\winterframework\pdbc\pdo\PdoTemplate;
use winterBootTests\Fixtures\Events\ChildEvent;
use winterBootTests\Fixtures\Events\Point;
use winterBootTests\Support\AppBoot;
use winterBootTests\Support\TestCase;

/**
 * Doc 11 (slimmed): plain listeners, durable listeners through the outbox
 * written in the publisher's transaction, and the relay.
 */
require_once __DIR__ . '/fixtures/events/EventShapes.php';

class EventsTest extends TestCase {

    private const APP = 'winterBootTests\\fixtures\\eventsapp\\EventsApp';

    private static function yml(string $db, string $events = "        outbox:\n            enabled: true\n"): string {
        return "    events:\n" . $events
            . "datasource:\n    -   name: db\n        isPrimary: true\n        url: \"sqlite:" . $db . "\"\n"
            . "        driverClass: dev\\winterframework\\pdbc\\pdo\\PdoDataSource\n";
    }

    private static function db(): string {
        return sys_get_temp_dir() . '/wb-events-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    private static function boot(string $db, array $requests, ?string $yml = null): array {
        $out = AppBoot::run(self::APP, $yml ?? self::yml($db), array_merge([['method' => 'POST', 'uri' => '/setup']], $requests));
        array_shift($out);
        return array_map(fn(array $r) => $r['body'], $out);
    }

    public function testPlainListenersRunInOrderAndDurableRowsCommitWithTheTransaction(): void {
        $db = self::db();
        try {
            [$ok, $rolledBack, $rows] = self::boot($db, [
                ['method' => 'POST', 'uri' => '/orders?id=1'],
                ['method' => 'POST', 'uri' => '/orders?id=2&fail=1'],
                ['method' => 'GET', 'uri' => '/rows'],
            ]);
            $this->assertSame(['placed:1', 'domain:winterBootTests\\fixtures\\eventsapp\\OrderPlaced'], $ok['journal'],
                'order then interface match; the durable listener does not run in publish()');
            $this->assertSame('RuntimeException', $rolledBack['error'] ?? null);
            $this->assertSame([1], $rows['orders']);
            $this->assertSame([['orders.mail', 'PENDING', 0, null, 'winterBootTests\\fixtures\\eventsapp\\OrderPlaced']],
                $rows['outbox'], 'the rolled-back order left no row');
        } finally {
            @unlink($db);
        }
    }

    public function testRelayDeliversDecodedEventsRetriesAndCompletes(): void {
        $db = self::db();
        try {
            [, , $failed, $rowsAfterFail, $retry, $again, $rows] = self::boot($db, [
                ['method' => 'POST', 'uri' => '/orders?id=7'],
                ['method' => 'POST', 'uri' => '/orders?id=8&txn=0'],
                ['method' => 'POST', 'uri' => '/relay?failMail=1'],
                ['method' => 'GET', 'uri' => '/rows'],
                ['method' => 'POST', 'uri' => '/relay?expire=1'],
                ['method' => 'POST', 'uri' => '/relay?expire=1'],
                ['method' => 'GET', 'uri' => '/rows'],
            ]);
            $this->assertSame(1, $failed['delivered'], 'one failure, one delivery');
            $lines = array_map(fn($l) => preg_replace('/:attempt\d:/', ':attempt:', $l), array_merge($failed['journal'], $retry['journal']));
            sort($lines);
            $this->assertSame([
                'mail:7:paid:2026-12-07T10:00:00+00:00:sku-7:-:attempt:id',
                'mail:8:new:2026-12-07T10:00:00+00:00:x:note:attempt:id',
            ], $lines, 'each event rebuilt with enum, date, list and constructor default; the untransacted one autocommitted');
            $pending = array_values(array_filter($rowsAfterFail['outbox'], fn($r) => $r[1] === 'PENDING'));
            $this->assertSame([['orders.mail', 'PENDING', 1, 'RuntimeException']], array_map(fn($r) => array_slice($r, 0, 4), $pending),
                'a failure stores the exception class only and retries later');
            $this->assertSame(1, count($retry['journal']));
            $this->assertTrue(str_contains($retry['journal'][0], 'attempt2'), 'the retried row is on its second attempt');
            $this->assertTrue(str_contains($failed['journal'][0], 'attempt1'));
            $this->assertSame(0, $again['delivered'], 'completed rows are not delivered twice');
            $final = array_map(fn($r) => array_slice($r, 0, 4), $rows['outbox']);
            sort($final);
            $this->assertSame([['orders.mail', 'COMPLETED', 1, null], ['orders.mail', 'COMPLETED', 2, null]], $final);
        } finally {
            @unlink($db);
        }
    }

    public function testAttemptsRunOutToFailed(): void {
        $db = self::db();
        $yml = self::yml($db, "        outbox:\n            enabled: true\n            maxAttempts: 2\n");
        try {
            [, , , $rows] = self::boot($db, [
                ['method' => 'POST', 'uri' => '/orders?id=3'],
                ['method' => 'POST', 'uri' => '/relay?failMail=1'],
                ['method' => 'POST', 'uri' => '/relay?failMail=1&expire=1'],
                ['method' => 'GET', 'uri' => '/rows'],
            ], $yml);
            $this->assertSame(['orders.mail', 'FAILED', 2, 'RuntimeException'], array_slice($rows['outbox'][0], 0, 4));
        } finally {
            @unlink($db);
        }
    }

    public function testRequireTransactionFailsClosed(): void {
        $db = self::db();
        $yml = self::yml($db, "        outbox:\n            enabled: true\n            requireTransaction: true\n");
        try {
            [$out, $rows] = self::boot($db, [
                ['method' => 'POST', 'uri' => '/orders?id=4&txn=0'],
                ['method' => 'GET', 'uri' => '/rows'],
            ], $yml);
            $this->assertSame('dev\\winterframework\\exception\\WinterException', $out['error'] ?? null);
            $this->assertSame([], $rows['outbox']);
        } finally {
            @unlink($db);
        }
    }

    public function testDurableListenerWithoutOutboxStopsStartup(): void {
        $fail = AppBoot::failure(self::APP, self::yml(self::db(), "        relay:\n            processes: 1\n"));
        $this->assertSame(EventError::OUTBOX_DISABLED->value, $fail['code'], $fail['message']);
    }

    public function testUnknownConfigKeyStopsStartup(): void {
        $fail = AppBoot::failure(self::APP, self::yml(self::db(), "        outbox:\n            enabled: true\n            inlineDelivery: true\n"));
        $this->assertSame(EventError::CONFIG_INVALID->value, $fail['code'], $fail['message']);
    }

    public function testListenerSignaturesAreCheckedAtBoot(): void {
        $bad = new class {
            public function none(): void {
            }

            public function scalar(int $x): void {
            }

            public function union(\DateTime|\ArrayObject $x): void {
            }

            public function publicationOnPlain(\ArrayObject $x, \dev\winterframework\event\EventPublication $p): void {
            }

            private function hidden(\ArrayObject $x): void {
            }

            public function ok(\ArrayObject $x): void {
            }
        };
        foreach (['none', 'scalar', 'union', 'publicationOnPlain', 'hidden'] as $m) {
            $code = '';
            try {
                (new EventListenerRegistry())->add(new \ReflectionMethod($bad, $m), new EventListener());
            } catch (\Throwable $e) {
                $code = $e->getWinterErrorCode()->value;
            }
            $this->assertSame(EventError::LISTENER_INVALID->value, $code, $m);
        }
        $r = new EventListenerRegistry();
        $r->add(new \ReflectionMethod($bad, 'ok'), new EventListener(durable: true, id: 'a'));
        $code = '';
        try {
            $r->add(new \ReflectionMethod($bad, 'ok'), new EventListener(durable: true, id: 'a'));
        } catch (\Throwable $e) {
            $code = $e->getWinterErrorCode()->value;
        }
        $this->assertSame(EventError::LISTENER_INVALID->value, $code, 'duplicate durable id');
    }

    public function testCodecRejectsWrongTypesAndNeverNamesClassesFromThePayload(): void {
        require_once __DIR__ . '/fixtures/eventsapp/DomainEvent.php';
        foreach (['OrderStatus', 'OrderLine', 'OrderPlaced'] as $c) {
            require_once __DIR__ . '/fixtures/eventsapp/' . $c . '.php';
        }
        $class = 'winterBootTests\\fixtures\\eventsapp\\OrderPlaced';
        $good = '{"orderId":1,"status":"paid","at":"2026-12-07T10:00:00+00:00","lines":[{"sku":"a","qty":1}]}';
        $e = EventCodec::decode($class, $good);
        $this->assertSame(null, $e->note, 'a missing property gets its constructor default');
        foreach ([
            '{"orderId":"1","status":"paid","at":"2026-12-07","lines":[]}',
            '{"orderId":1,"status":"lost","at":"2026-12-07","lines":[]}',
            '{"orderId":1,"status":"paid","at":"2026-12-07","lines":[{"sku":"a"}]}',
            '{"orderId":1,"status":"paid","at":"2026-12-07","lines":{"x":1}}',
            '{"status":"paid","at":"2026-12-07","lines":[]}',
            'not json',
        ] as $i => $bad) {
            $code = '';
            try {
                EventCodec::decode($class, $bad);
            } catch (\Throwable $ex) {
                $code = $ex->getWinterErrorCode()->value;
            }
            $this->assertSame(EventError::DECODE_FAILED->value, $code, 'case ' . $i);
        }
        $withClass = '{"orderId":1,"status":"paid","at":"2026-12-07","lines":[],"note":{"__class":"SplFileObject"}}';
        $code = '';
        try {
            EventCodec::decode($class, $withClass);
        } catch (\Throwable $ex) {
            $code = $ex->getWinterErrorCode()->value;
        }
        $this->assertSame(EventError::DECODE_FAILED->value, $code, 'an object where a string is declared is refused');
    }

    public function testBackoffGrowsAndIsCapped(): void {
        $c = new EventsConfig(backoffInitialMs: 1000, backoffMultiplier: 2.0, backoffMaxMs: 5000);
        $this->assertSame([1000, 2000, 4000, 5000], [$c->backoffMs(1), $c->backoffMs(2), $c->backoffMs(3), $c->backoffMs(4)]);
        $code = '';
        try {
            new EventsConfig(table: 'x; DROP TABLE y');
        } catch (\Throwable $e) {
            $code = $e->getWinterErrorCode()->value;
        }
        $this->assertSame(EventError::CONFIG_INVALID->value, $code);
    }

    public function testUndecodableEventShapesAreRefusedBeforeAnyRowIsWritten(): void {
        foreach (['UntypedArrayEvent', 'SerializableEvent', 'InterfacePropertyEvent'] as $c) {
            $code = '';
            try {
                EventCodec::assertDecodable('winterBootTests\\Fixtures\\Events\\' . $c);
            } catch (\Throwable $e) {
                $code = $e->getWinterErrorCode()->value;
            }
            $this->assertSame(EventError::ENCODE_FAILED->value, $code, $c);
        }
        EventCodec::assertDecodable(ChildEvent::class);
        $e = new ChildEvent('acme', [new Point(3)]);
        $back = EventCodec::decode(ChildEvent::class, EventCodec::encode($e));
        $this->assertTrue($back == $e, 'inherited promoted readonly properties round-trip');
        $this->assertSame(2, $back->version);
    }

    public function testDurableListenerTypedWithAnInterface(): void {
        $r = new EventListenerRegistry();
        $r->add(new \ReflectionMethod(\winterBootTests\Fixtures\Events\ShapeListener::class, 'onShape'),
            new EventListener(durable: true, id: 'shapes'));
        $this->assertSame(['shapes'], array_map(fn($d) => $d->id, $r->forEvent(new Point(1))));
        $this->assertSame([], $r->forEvent(new \ArrayObject()));
    }

    private static function store(string $file, array $config = []): array {
        $c = new DataSourceConfig();
        $c->setName('outbox');
        $c->setUrl('sqlite:' . $file);
        $ds = new PdoDataSource($c);
        $store = new OutboxStore($ds, new EventsConfig(...$config));
        $tpl = new PdoTemplate($ds);
        foreach ($store->getCreateTableSql('sqlite') as $sql) {
            $tpl->update($sql, []);
        }
        return [$store, $tpl];
    }

    public function testClaimsAreExclusiveExpireAndFenceCompletion(): void {
        $file = self::db();
        try {
            [$store] = self::store($file, ['claimTtlMs' => 5000]);
            $store->insert('e1', 'X', '{}', [['listenerId' => 'l'], ['listenerId' => 'other']]);
            $now = \dev\winterframework\core\System::currentTimeMillis();
            $a = $store->claim(['l'], 10, 'token-a', $now);
            $this->assertSame(1, count($a), 'only the listener ids asked for');
            $this->assertSame([], $store->claim(['l'], 10, 'token-b', $now + 1000), 'a held claim is not taken');
            $b = $store->claim(['l'], 10, 'token-b', $now + 6000);
            $this->assertSame([$a[0]['id']], array_column($b, 'id'), 'an expired claim is taken over');
            $this->assertSame(2, (int)$b[0]['attempts']);
            $this->assertFalse($store->complete($a[0]['id'], 'token-a'), 'the stale token cannot complete');
            $this->assertTrue($store->complete($b[0]['id'], 'token-b'));
            $this->assertSame([], $store->claim(['l'], 10, 'token-c', $now + 60000), 'completed rows are not claimed');
        } finally {
            @unlink($file);
        }
    }

    public function testCleanupDeletesOldCompletedRowsOnly(): void {
        $file = self::db();
        try {
            [$store, $tpl] = self::store($file, ['retentionCompletedMs' => 1000]);
            $store->insert('e1', 'X', '{}', [['listenerId' => 'l'], ['listenerId' => 'l']]);
            $rows = $store->claim(['l'], 10, 't');
            $store->complete($rows[0]['id'], 't');
            $store->fail($rows[1]['id'], 't', 1, 'E', true);
            $now = \dev\winterframework\core\System::currentTimeMillis();
            $this->assertSame(0, $store->cleanup($now), 'not old enough');
            $this->assertSame(1, $store->cleanup($now + 5000));
            $this->assertSame(['FAILED'], array_column($tpl->queryForList('SELECT status FROM winter_event_publication', []), 'status'));
        } finally {
            @unlink($file);
        }
    }

    public function testListenersAddedByModulesAreRegistered(): void {
        $db = self::db();
        $yml = self::yml($db) . "modules:\n    - module: winterBootTests\\fixtures\\eventsmodule\\ListenerModule\n      enabled: true\n";
        try {
            [$out] = self::boot($db, [['method' => 'POST', 'uri' => '/orders?id=1']], $yml);
            $this->assertSame(['placed:1', 'module:1', 'domain:winterBootTests\\fixtures\\eventsapp\\OrderPlaced'], $out['journal']);
        } finally {
            @unlink($db);
        }
    }
}
