<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsmodule;

use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\event\EventListener;
use winterBootTests\fixtures\eventsapp\Journal;
use winterBootTests\fixtures\eventsapp\OrderPlaced;

#[Component]
class ModuleListener {
    #[EventListener(order: 3)]
    public function onPlaced(OrderPlaced $e): void {
        Journal::$lines[] = 'module:' . $e->orderId;
    }
}
