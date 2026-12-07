<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

use dev\winterframework\event\ApplicationEventPublisher;
use dev\winterframework\pdbc\PdbcTemplate;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Service;
use dev\winterframework\txn\stereotype\Transactional;

#[Service]
class OrderService {
    #[Autowired]
    private ApplicationEventPublisher $events;

    #[Autowired]
    private PdbcTemplate $db;

    #[Transactional]
    public function place(int $id, bool $fail): void {
        $this->db->update('INSERT INTO orders (id) VALUES (' . $id . ')', []);
        $this->events->publish(new OrderPlaced($id, OrderStatus::PAID, new \DateTimeImmutable('2026-12-07T10:00:00+00:00'),
            [new OrderLine('sku-' . $id, 1)]));
        if ($fail) {
            throw new \RuntimeException('rolled back');
        }
    }

    public function placeWithoutTransaction(int $id): void {
        $this->events->publish(new OrderPlaced($id, OrderStatus::NEW, new \DateTimeImmutable('2026-12-07T10:00:00+00:00'),
            [new OrderLine('x', 2)], 'note'));
    }
}
