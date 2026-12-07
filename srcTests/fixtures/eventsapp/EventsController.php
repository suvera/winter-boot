<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\event\outbox\OutboxRelay;
use dev\winterframework\event\outbox\OutboxStore;
use dev\winterframework\pdbc\DataSource;
use dev\winterframework\pdbc\PdbcTemplate;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestParam;

#[RestController]
class EventsController {
    #[Autowired]
    private ApplicationContext $ctx;

    #[Autowired]
    private OrderService $orders;

    #[Autowired]
    private PdbcTemplate $db;

    private function store(): OutboxStore {
        return new OutboxStore($this->ctx->beanByClass(DataSource::class), $this->ctx->beanByClass(EventsConfig::class));
    }

    #[PostMapping(path: 'setup')]
    public function setup(): array {
        $this->db->update('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY)', []);
        foreach ($this->store()->getCreateTableSql('sqlite') as $sql) {
            $this->db->update($sql, []);
        }
        return ['ok' => true];
    }

    #[PostMapping(path: 'orders')]
    public function place(#[RequestParam(source: 'get')] int $id, #[RequestParam(source: 'get', required: false)] int $fail = 0,
                          #[RequestParam(source: 'get', required: false)] int $txn = 1): array {
        Journal::$lines = [];
        try {
            $txn ? $this->orders->place($id, $fail === 1) : $this->orders->placeWithoutTransaction($id);
        } catch (\Throwable $e) {
            return ['error' => $e::class, 'journal' => Journal::$lines];
        }
        return ['journal' => Journal::$lines];
    }

    #[PostMapping(path: 'relay')]
    public function relay(#[RequestParam(source: 'get', required: false)] int $failMail = 0,
                          #[RequestParam(source: 'get', required: false)] int $expire = 0): array {
        Journal::$lines = [];
        Journal::$failMail = $failMail;
        if ($expire) {
            // make every pending row due now (as if the backoff had passed)
            $this->db->update("UPDATE winter_event_publication SET next_attempt_at = 0 WHERE status = 'PENDING'", []);
        }
        $relay = new OutboxRelay($this->ctx, $this->ctx->beanByClass(EventListenerRegistry::class), $this->store(),
            $this->ctx->beanByClass(EventsConfig::class));
        $n = $relay->pollOnce();
        return ['delivered' => $n, 'journal' => Journal::$lines];
    }

    #[GetMapping(path: 'rows')]
    public function rows(): array {
        return [
            'orders' => array_map('intval', array_column($this->db->queryForList('SELECT id FROM orders ORDER BY id', []), 'id')),
            'outbox' => array_map(fn(array $r) => [$r['listener_id'], $r['status'], (int)$r['attempts'], $r['last_error'],
                $r['event_type']], $this->db->queryForList('SELECT listener_id, status, attempts, last_error, event_type'
                . ' FROM winter_event_publication ORDER BY published_at, id', [])),
        ];
    }
}
