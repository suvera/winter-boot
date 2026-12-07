<?php
declare(strict_types=1);

namespace dev\winterframework\event;

/** One #[EventListener] method (2.4+). */
final class EventListenerDefinition {
    public function __construct(
        public readonly string $id,
        public readonly string $className,
        public readonly string $methodName,
        /** Class or interface the event must be an instance of. */
        public readonly string $eventType,
        public readonly int $order,
        public readonly bool $durable,
        public readonly bool $wantsPublication,
    ) {
    }

    public function name(): string {
        return $this->className . '::' . $this->methodName;
    }
}
