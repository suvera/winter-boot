<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area APIVER: API versioning (doc 10). The four request errors are 400s;
 * the others stop startup or a client call. Numbers are never reused.
 */
enum ApiVersionError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED           = 'WINTER-APIVER-0000';
    case INVALID                = 'WINTER-APIVER-0001';
    case MISSING                = 'WINTER-APIVER-0002';
    case UNSUPPORTED            = 'WINTER-APIVER-0003';
    case NOT_ACCEPTABLE         = 'WINTER-APIVER-0004';
    case CONFIG_INVALID         = 'WINTER-APIVER-0005';
    case DUPLICATE_MAPPING      = 'WINTER-APIVER-0006';
    case CLIENT_VERSION_INVALID = 'WINTER-APIVER-0007';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified API version error',
            self::INVALID => 'Invalid API version',
            self::MISSING => 'API version is required',
            self::UNSUPPORTED => 'Unsupported API version',
            self::NOT_ACCEPTABLE => 'API version not available for this endpoint',
            self::CONFIG_INVALID => 'Invalid API versioning configuration',
            self::DUPLICATE_MAPPING => 'Two endpoints declare the same API version for one path and method',
            self::CLIENT_VERSION_INVALID => 'Invalid API version for a client call',
        };
    }
}
