<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area REST: RestTemplate, transports, streaming and the SSE client. Numbers are never reused or renumbered. */
enum RestError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED         = 'WINTER-REST-0000';
    case CLIENT_FAILED        = 'WINTER-REST-0001';
    case HTTP_STATUS          = 'WINTER-REST-0002';
    case HTTP_CLIENT_ERROR    = 'WINTER-REST-0003';
    case HTTP_SERVER_ERROR    = 'WINTER-REST-0004';
    case TIMEOUT              = 'WINTER-REST-0005';
    case STREAM_DECODE        = 'WINTER-REST-0006';
    case SSE_ERROR            = 'WINTER-REST-0007';
    case NDJSON_LINE_TOO_LONG = 'WINTER-REST-0008';
    case DESTINATION_CHANGED  = 'WINTER-REST-0009';
    case DOT_SEGMENT          = 'WINTER-REST-0010';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified REST client error',
            self::CLIENT_FAILED => 'REST client request failed',
            self::HTTP_STATUS => 'The remote server answered with an error status',
            self::HTTP_CLIENT_ERROR => 'The remote server answered with a 4xx status',
            self::HTTP_SERVER_ERROR => 'The remote server answered with a 5xx status',
            self::TIMEOUT => 'REST client request timed out',
            self::STREAM_DECODE => 'Could not decode the response stream',
            self::SSE_ERROR => 'Server-sent events failed',
            self::NDJSON_LINE_TOO_LONG => 'An NDJSON line exceeds the maximum size',
            self::DESTINATION_CHANGED => 'A request customizer changed the scheme, host or port',
            self::DOT_SEGMENT => 'A URI variable is "." or "..", which would change the request path',
        };
    }
}
