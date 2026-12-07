<?php
declare(strict_types=1);

namespace dev\winterframework\openapi\schema;

use dev\winterframework\schema\SchemaConstraintContributor;
use dev\winterframework\schema\SchemaDeriver;
use dev\winterframework\validation\Constraint;
use dev\winterframework\validation\constraints\Email;
use dev\winterframework\validation\constraints\Length;
use dev\winterframework\validation\constraints\NotBlank;
use dev\winterframework\validation\constraints\NotEmpty;
use dev\winterframework\validation\constraints\NotNull;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\constraints\Size;
use dev\winterframework\validation\Groups;

/**
 * Validation constraints (default group only: the document describes what
 * a default request must satisfy) as JSON Schema keywords. Custom
 * constraints add nothing unless they implement SchemaConstraintContributor
 * themselves. A #[Pattern] is emitted only when its regex reads the same
 * in ECMA-262; otherwise it is left out (the server still enforces it).
 */
final class ValidationSchemaContributor implements SchemaConstraintContributor {

    public function contribute(\ReflectionProperty|\ReflectionParameter $target, array $schema): array {
        $patterns = [];
        foreach ($target->getAttributes() as $attr) {
            if (!is_a($attr->getName(), Constraint::class, true)) {
                continue;
            }
            $c = $attr->newInstance();
            if (!in_array(Groups::DEFAULT, Groups::orDefault($c->getGroups()), true)) {
                continue;
            }
            if ($c instanceof SchemaConstraintContributor) {
                $schema = $c->contribute($target, $schema);
                continue;
            }
            switch (true) {
                case $c instanceof NotNull:
                    $schema = self::required(self::nonNull($schema));
                    break;
                case $c instanceof NotBlank:
                    $schema = self::required(self::nonNull($schema));
                    if (self::is($schema, 'string')) {
                        $schema['minLength'] = max(1, $schema['minLength'] ?? 0);
                        $patterns[] = '\\S';
                    }
                    break;
                case $c instanceof NotEmpty:
                    $schema = self::required(self::nonNull($schema));
                    if (self::is($schema, 'string')) {
                        $schema['minLength'] = max(1, $schema['minLength'] ?? 0);
                    } elseif (self::is($schema, 'array')) {
                        $schema['minItems'] = max(1, $schema['minItems'] ?? 0);
                    }
                    break;
                case $c instanceof Length:
                    if ($c->min > 0) {
                        $schema['minLength'] = $c->min;
                    }
                    if ($c->max !== PHP_INT_MAX) {
                        $schema['maxLength'] = $c->max;
                    }
                    break;
                case $c instanceof Size:
                    if ($c->min > 0) {
                        $schema['minItems'] = $c->min;
                    }
                    if ($c->max !== PHP_INT_MAX) {
                        $schema['maxItems'] = $c->max;
                    }
                    break;
                case $c instanceof Range:
                    if ($c->min !== null) {
                        $schema['minimum'] = $c->min;
                    }
                    if ($c->max !== null) {
                        $schema['maximum'] = $c->max;
                    }
                    break;
                case $c instanceof Email:
                    $schema['format'] = 'email';
                    $schema['maxLength'] = min(Email::MAX_BYTES, $schema['maxLength'] ?? PHP_INT_MAX);
                    break;
                case $c instanceof Pattern:
                    $ecma = self::ecmaPattern($c->regex);
                    if ($ecma !== null) {
                        $patterns[] = $ecma;
                    }
                    break;
            }
        }
        if ($patterns && isset($schema['pattern'])) {
            // Keep the pattern already there (a path variable's route pattern).
            array_unshift($patterns, $schema['pattern']);
            unset($schema['pattern']);
        }
        if (count($patterns) === 1) {
            $schema['pattern'] = $patterns[0];
        } elseif ($patterns) {
            $schema['allOf'] = array_map(fn(string $p) => ['pattern' => $p], $patterns);
        }
        return $schema;
    }

    /**
     * The whole-value ECMA-262 form "^(?:body)$" of a delimited PHP regex,
     * or null when it uses something ECMA reads differently (lookbehind,
     * possessive or atomic groups, \A \z \Z \h \K, verbs, inline flags,
     * modifiers other than u and D).
     */
    public static function ecmaPattern(string $regex): ?string {
        $src = ltrim($regex);
        if ($src === '' || ctype_alnum($src[0]) || $src[0] === '\\') {
            return null;
        }
        $brackets = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];
        $close = $brackets[$src[0]] ?? $src[0];
        $end = strrpos($src, $close);
        if ($end === false || $end === 0) {
            return null;
        }
        $body = substr($src, 1, $end - 1);
        $mods = substr($src, $end + 1);
        if (trim($mods, 'uD') !== '') {
            return null;
        }
        $unsupported = '/\(\?<[=!]|\(\?>|\(\?[a-zA-Z^-]|\(\*|\(\?P|\(\?\||\(\?R|\(\?\d|\\\\[AzZhHKGRXQE]|[*+?}]\+/';
        if (preg_match($unsupported, $body) === 1) {
            return null;
        }
        return '^(?:' . $body . ')$';
    }

    private static function required(array $schema): array {
        $schema[SchemaDeriver::REQUIRED_MARKER] = true;
        return $schema;
    }

    private static function is(array $schema, string $type): bool {
        return in_array($type, (array)($schema['type'] ?? []), true);
    }

    private static function nonNull(array $schema): array {
        if (isset($schema['type']) && is_array($schema['type'])) {
            $types = array_values(array_diff($schema['type'], ['null']));
            $schema['type'] = count($types) === 1 ? $types[0] : $types;
            if (isset($schema['enum'])) {
                $schema['enum'] = array_values(array_filter($schema['enum'], fn($v) => $v !== null));
            }
            if (isset($schema['default']) && $schema['default'] === null) {
                unset($schema['default']);
            }
        } elseif (isset($schema['anyOf']) && count($schema['anyOf']) === 2 && in_array(['type' => 'null'], $schema['anyOf'], true)) {
            $rest = array_values(array_filter($schema['anyOf'], fn($s) => $s !== ['type' => 'null']));
            $other = $schema;
            unset($other['anyOf']);
            $schema = $rest[0] + $other;
        }
        return $schema;
    }
}
