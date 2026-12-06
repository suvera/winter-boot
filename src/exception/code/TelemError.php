<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TELEM: Telemetry and actuator. Numbers are never reused or renumbered. */
enum TelemError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-TELEM-0000';

    public function template(): string {
        return 'Unclassified telemetry error';
    }
}
