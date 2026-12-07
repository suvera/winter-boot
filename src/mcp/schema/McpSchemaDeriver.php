<?php
declare(strict_types=1);

namespace dev\winterframework\mcp\schema;

use dev\winterframework\mcp\exception\McpSchemaException;
use dev\winterframework\schema\SchemaDeriver;
use dev\winterframework\schema\SchemaException;
use dev\winterframework\schema\SchemaMode;

/**
 * The MCP view of SchemaDeriver: "$defs" references, an inlined root and
 * McpSchemaException for types that can't be described.
 *
 * @deprecated since 2.4 for use outside MCP: use \dev\winterframework\schema\SchemaDeriver.
 */
final class McpSchemaDeriver extends SchemaDeriver {

    /**
     * @param bool $input input schemas close objects (additionalProperties: false)
     * @param bool $plainJsonEncode the value is serialized by json_encode()
     *        (a REST response body); only backed enums are describable then
     */
    public function __construct(bool $input, bool $plainJsonEncode = false) {
        parent::__construct(match (true) {
            $input => SchemaMode::INPUT,
            $plainJsonEncode => SchemaMode::REST_BODY,
            default => SchemaMode::OUTPUT,
        });
    }

    public static function forInput(): self {
        return new self(true);
    }

    /** Output serialized by McpResultSerializer (service tools). */
    public static function forOutput(): self {
        return new self(false);
    }

    /** Output serialized by the HTTP response renderer (REST tools). */
    public static function forRestOutput(): self {
        return new self(false, true);
    }

    protected function error(string $message): SchemaException {
        return new McpSchemaException($message);
    }
}
