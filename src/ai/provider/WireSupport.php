<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider;

/** Pure JSON-shape helpers shared by the provider wires. */
final class WireSupport {
    private function __construct() {
    }

    /** A tool's arguments as a JSON object (an empty PHP array would encode as []). */
    public static function object(array $value): array|\stdClass {
        return $value === [] ? new \stdClass() : $value;
    }

    /** Tool-call arguments for replay: the model's own JSON when it is a valid object, else $arguments. */
    public static function replayArguments(?string $raw, ?array $arguments): array|\stdClass {
        if ($raw !== null && trim($raw) !== '') {
            try {
                $value = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
                if ($value instanceof \stdClass) {
                    return $value;
                }
            } catch (\JsonException) {
            }
        }
        return self::object($arguments ?? []);
    }

    /** A JSON Schema with empty "properties" maps encoded as objects; $schema keys dropped. */
    public static function schema(array $schema): array {
        unset($schema['$schema']);
        $schema['type'] ??= 'object';
        return self::fixMaps($schema);
    }

    private static function fixMaps(array $node): array {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (in_array($key, ['properties', '$defs', 'definitions', 'patternProperties'], true) && $value === []) {
                $node[$key] = new \stdClass();
                continue;
            }
            $node[$key] = self::fixMaps($value);
        }
        return $node;
    }
}
