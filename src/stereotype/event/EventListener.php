<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\event;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/**
 * Runs the method for every published event that is an instance of its
 * first parameter's type (2.4+).
 *
 * Plain listeners run inside publish(), in the publisher's coroutine;
 * their exceptions reach the publisher. A durable listener gets an outbox
 * row written with the publisher's transaction and is called later by the
 * relay process, at least once; it may take an EventPublication second
 * parameter (event id for deduplication, attempt number).
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class EventListener implements StereoType {
    public function __construct(
        /** Lower runs first; ties ordered by "Class::method". Plain listeners only. */
        public int $order = 0,
        /** Deliver through the outbox (needs winter.events.outbox.enabled). */
        public bool $durable = false,
        /** Stable id stored in outbox rows; default "Fqcn::method". Set it before renaming a class or method. */
        public string $id = '',
    ) {
    }

    public function init(object $ref): void {
    }
}
