<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area EVENT: application events and the outbox (doc 11). Numbers are
 * never reused.
 */
enum EventError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-EVENT-0000';
    case CONFIG_INVALID = 'WINTER-EVENT-0001';
    case LISTENER_INVALID = 'WINTER-EVENT-0002';
    case OUTBOX_DISABLED = 'WINTER-EVENT-0003';
    case ENCODE_FAILED = 'WINTER-EVENT-0004';
    case PAYLOAD_TOO_LARGE = 'WINTER-EVENT-0005';
    case NO_TRANSACTION = 'WINTER-EVENT-0006';
    case OUTBOX_WRITE_FAILED = 'WINTER-EVENT-0007';
    case DECODE_FAILED = 'WINTER-EVENT-0008';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified event error',
            self::CONFIG_INVALID => 'Invalid winter.events configuration',
            self::LISTENER_INVALID => 'Invalid #[EventListener] method',
            self::OUTBOX_DISABLED => 'A durable listener needs winter.events.outbox.enabled',
            self::ENCODE_FAILED => 'Event cannot be encoded as JSON',
            self::PAYLOAD_TOO_LARGE => 'Encoded event exceeds winter.events.outbox.maxPayloadBytes',
            self::NO_TRANSACTION => 'No transaction is open on the outbox DataSource',
            self::OUTBOX_WRITE_FAILED => 'Outbox row could not be written',
            self::DECODE_FAILED => 'Outbox payload cannot be decoded into the listener event type',
        };
    }
}
