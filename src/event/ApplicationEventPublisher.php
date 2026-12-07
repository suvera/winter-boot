<?php
declare(strict_types=1);

namespace dev\winterframework\event;

/** Publishes application events to #[EventListener] methods (2.4+). */
interface ApplicationEventPublisher {
    /**
     * Writes one outbox row per matching durable listener (on the outbox
     * DataSource's connection, so inside this coroutine's transaction when
     * one is open there), then runs the matching plain listeners in order.
     * A plain listener's exception propagates and stops the rest.
     *
     * @return string the event id (also the outbox rows' event_id)
     */
    public function publish(object $event): string;
}
