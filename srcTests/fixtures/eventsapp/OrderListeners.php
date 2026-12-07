<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

use dev\winterframework\event\EventPublication;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\event\EventListener;

#[Component]
class OrderListeners {
    #[EventListener(order: 5)]
    public function anyDomainEvent(DomainEvent $e): void {
        Journal::$lines[] = 'domain:' . $e::class;
    }

    #[EventListener(order: 1)]
    public function placed(OrderPlaced $e): void {
        Journal::$lines[] = 'placed:' . $e->orderId;
    }

    #[EventListener(durable: true, id: 'orders.mail')]
    public function mail(OrderPlaced $e, EventPublication $p): void {
        if (Journal::$failMail > 0) {
            Journal::$failMail--;
            throw new \RuntimeException('smtp down');
        }
        Journal::$lines[] = 'mail:' . $e->orderId . ':' . $e->status->value . ':' . $e->at->format('c') . ':'
            . $e->lines[0]->sku . ':' . ($e->note ?? '-') . ':attempt' . $p->attempt . ':' . ($p->eventId !== '' ? 'id' : '');
    }
}
