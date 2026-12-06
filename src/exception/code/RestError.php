<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area REST: RestTemplate, transports, streaming and the SSE client. Numbers are never reused or renumbered. */
enum RestError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-REST-0000';

    public function template(): string {
        return 'Unclassified REST client error';
    }
}
