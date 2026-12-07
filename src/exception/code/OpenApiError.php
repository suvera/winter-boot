<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area OPENAPI: OpenAPI documents (doc 03). Schema failures are handled
 * internally; the others stop startup or the export command. Numbers
 * are never reused.
 */
enum OpenApiError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED       = 'WINTER-OPENAPI-0000';
    case SCHEMA_UNSUPPORTED = 'WINTER-OPENAPI-0001';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified OpenAPI error',
            self::SCHEMA_UNSUPPORTED => 'Type cannot be described as JSON Schema',
        };
    }
}
