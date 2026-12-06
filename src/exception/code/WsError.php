<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area WS: WebSocket. Numbers are never reused or renumbered. */
enum WsError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-WS-0000';

    public function template(): string {
        return 'Unclassified WebSocket error';
    }
}
