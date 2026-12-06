<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area SESSION: Request sessions. Numbers are never reused or renumbered. */
enum SessionError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-SESSION-0000';

    public function template(): string {
        return 'Unclassified session error';
    }
}
