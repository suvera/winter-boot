<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TELEM: Telemetry and actuator. Numbers are never reused or renumbered. */
enum TelemError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED        = 'WINTER-TELEM-0000';
    case LABEL_ENCODE_FAILED = 'WINTER-TELEM-0001';
    case LABEL_DECODE_FAILED = 'WINTER-TELEM-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified telemetry error',
            self::LABEL_ENCODE_FAILED => 'Could not encode the metric label values',
            self::LABEL_DECODE_FAILED => 'Could not decode the metric label values',
        };
    }
}
