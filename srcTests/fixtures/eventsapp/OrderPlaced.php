<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

final class OrderPlaced implements DomainEvent {
    /** @param OrderLine[] $lines */
    public function __construct(
        public readonly int $orderId,
        public readonly OrderStatus $status,
        public readonly \DateTimeImmutable $at,
        public readonly array $lines,
        public readonly ?string $note = null,
    ) {
    }
}
