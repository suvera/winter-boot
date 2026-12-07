<?php
declare(strict_types=1);

namespace dev\winterframework\schema;

/**
 * How SchemaDeriver describes classes.
 *
 * - INPUT: DTOs under their #[JsonProperty] names, closed objects (request
 *   bodies, MCP input).
 * - OUTPUT: DTOs under their #[JsonProperty] names, open objects (MCP
 *   service output, JsonValueCodec output).
 * - REST_BODY: a body json_encode() renders without a declared type: only
 *   backed enums are describable, any other class fails.
 * - TYPED_BODY: a body json_encode() renders whose type the developer
 *   declared: public properties under their PHP names at any depth,
 *   nothing required, JsonSerializable classes accept anything.
 */
enum SchemaMode {
    case INPUT;
    case OUTPUT;
    case REST_BODY;
    case TYPED_BODY;
}
