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

    case UNCLASSIFIED = 'WINTER-OPENAPI-0000';
    case SCHEMA_UNSUPPORTED = 'WINTER-OPENAPI-0001';
    case CONFIG_INVALID = 'WINTER-OPENAPI-0002';
    case OPERATION_ID_CLASH = 'WINTER-OPENAPI-0003';
    case COMPONENT_NAME_CLASH = 'WINTER-OPENAPI-0004';
    case API_RESPONSE_INVALID = 'WINTER-OPENAPI-0005';
    case DOCUMENT_PATH_COLLISION = 'WINTER-OPENAPI-0006';
    case ERROR_SCHEMA_PROVIDER_AMBIGUOUS = 'WINTER-OPENAPI-0007';
    // 0008 (UI refused) is reserved for the documentation UI, not in this release.
    case ROUTE_CLASH = 'WINTER-OPENAPI-0009';
    case EXPORT_FAILED = 'WINTER-OPENAPI-0010';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified OpenAPI error',
            self::SCHEMA_UNSUPPORTED => 'Type cannot be described as JSON Schema',
            self::CONFIG_INVALID => 'Invalid OpenAPI configuration',
            self::OPERATION_ID_CLASH => 'Two operations share one operationId',
            self::COMPONENT_NAME_CLASH => 'Two schemas share one component name',
            self::API_RESPONSE_INVALID => 'Invalid #[ApiResponse] declaration',
            self::DOCUMENT_PATH_COLLISION => 'Two operations share one path and method in a document',
            self::ERROR_SCHEMA_PROVIDER_AMBIGUOUS => 'More than one ErrorResponseSchemaProvider bean',
            self::ROUTE_CLASH => 'The OpenAPI document path is already used',
            self::EXPORT_FAILED => 'OpenAPI export failed',
        };
    }
}
