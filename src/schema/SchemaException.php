<?php
declare(strict_types=1);

namespace dev\winterframework\schema;

use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\WinterException;

/**
 * A PHP type that can't be described as JSON Schema. OpenAPI turns it
 * into "no schema" ({}) plus a DEBUG line; MCP throws its own subclass.
 */
class SchemaException extends WinterException {
    protected const DEFAULT_ERROR_CODE = OpenApiError::SCHEMA_UNSUPPORTED;
}
