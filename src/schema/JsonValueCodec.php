<?php
declare(strict_types=1);

namespace dev\winterframework\schema;

use BackedEnum;
use DateTimeInterface;
use dev\winterframework\mcp\schema\McpSchemaDeriver;
use JsonSerializable;
use ReflectionClass;
use Traversable;
use UnitEnum;

/**
 * PHP value to a JSON-encodable value (2.4+, extracted from McpValueCodec,
 * shared by MCP tool results and #[HttpExchange] request bodies):
 *  - DTOs by their public / #[JsonProperty] properties (JSON names);
 *  - backed enums by value, unit enums by name;
 *  - DateTimeInterface as an ATOM (RFC 3339) string.
 * Messages name the subject and the PHP type only, never a value.
 */
final class JsonValueCodec {

    public const MAX_DEPTH = 64;
    public const FAIL_TOO_DEEP = 1;
    public const FAIL_NOT_FINITE = 2;
    public const FAIL_UNSUPPORTED = 3;

    /**
     * @param \Closure(int, string): \Throwable $fail builds the exception for a value JSON can't
     *        represent, from a FAIL_* kind and a message naming the PHP type only
     */
    public static function toJson(mixed $value, \Closure $fail, int $depth = 0): mixed {
        if ($depth > self::MAX_DEPTH) {
            throw $fail(self::FAIL_TOO_DEEP, 'nested too deeply (cycle?)');
        }
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }
        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw $fail(self::FAIL_NOT_FINITE, 'contains NaN or infinity');
            }
            return $value;
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if ($value instanceof JsonSerializable) {
            return self::toJson($value->jsonSerialize(), $fail, $depth + 1);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::toJson($v, $fail, $depth + 1);
            }
            return $out;
        }
        if ($value instanceof Traversable) {
            return self::toJson(iterator_to_array($value, false), $fail, $depth + 1);
        }
        if (is_object($value)) {
            $out = [];
            foreach (McpSchemaDeriver::dtoProperties(new ReflectionClass($value)) as $jsonName => $prop) {
                if (!$prop->isInitialized($value)) {
                    continue;
                }
                $out[$jsonName] = self::toJson($prop->getValue($value), $fail, $depth + 1);
            }
            // An object with no properties is still a JSON object.
            return $out === [] ? new \stdClass() : $out;
        }
        throw $fail(self::FAIL_UNSUPPORTED, 'contains a ' . get_debug_type($value));
    }
}
