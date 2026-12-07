<?php
declare(strict_types=1);

namespace dev\winterframework\event;

/**
 * What a durable listener may take as its second parameter (2.4+).
 * Delivery is at least once: deduplicate side effects by $eventId.
 */
final class EventPublication {
    public function __construct(
        public readonly string $eventId,
        public readonly string $listenerId,
        /** 1 on the first delivery. */
        public readonly int $attempt,
        /** Epoch milliseconds. */
        public readonly int $publishedAt,
    ) {
    }
}
