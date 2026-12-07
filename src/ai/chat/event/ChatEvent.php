<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

/**
 * An event of a streamed run (2.4+). type() is the SSE event name and
 * toArray() the JSON payload a controller relays, e.g.
 * `$sse->event($e->type(), $e->toArray())`. Payloads never carry tool
 * arguments or results.
 */
abstract class ChatEvent {
    abstract public function type(): string;

    abstract public function toArray(): array;
}
