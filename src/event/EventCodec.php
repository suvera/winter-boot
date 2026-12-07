<?php
declare(strict_types=1);

namespace dev\winterframework\event;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\schema\JsonValueCodec;
use dev\winterframework\schema\PhpDocTypeParser;
use dev\winterframework\schema\SchemaDeriver;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use UnitEnum;

/**
 * Events as outbox JSON (2.4+). Encoding is JsonValueCodec (public and
 * #[JsonProperty] properties under their JSON names, enums by value or
 * name, dates as RFC 3339). Decoding rebuilds the object WITHOUT calling
 * its constructor, filling those properties by reflection (readonly ones
 * too) from their declared PHP and PHPDoc types.
 *
 * Only classes reachable from the declared types are ever instantiated:
 * nothing in the payload names a class, and nothing is unserialize()d.
 * Messages name the class and property, never a value.
 */
final class EventCodec {

    public const MAX_DEPTH = 64;

    /** @throws WinterException WINTER-EVENT-0004 */
    public static function encode(object $event): string {
        $value = JsonValueCodec::toJson($event, fn(int $kind, string $message) =>
            new WinterException('Event ' . get_class($event) . ': ' . $message)
                ->withWinterErrorCode(EventError::ENCODE_FAILED));
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new WinterException('Event ' . get_class($event) . ' cannot be encoded as JSON', 0, $e)
                ->withWinterErrorCode(EventError::ENCODE_FAILED);
        }
    }

    /** @var array<string, true> classes already checked by assertDecodable() */
    private static array $checked = [];

    /**
     * Fails when the relay could not rebuild events of $class from their
     * JSON: an untyped or PHPDoc-less array property, mixed/object, an
     * interface or abstract type, or a JsonSerializable class (its JSON is
     * code, not properties). Checked once per class, before a row is written.
     *
     * @throws WinterException WINTER-EVENT-0004
     */
    public static function assertDecodable(string $class): void {
        if (isset(self::$checked[$class])) {
            return;
        }
        self::walkClass($class, $class, []);
        self::$checked[$class] = true;
    }

    private static function walkClass(string $class, string $where, array $seen): void {
        if (isset($seen[$class]) || is_subclass_of($class, UnitEnum::class)
            || $class === DateTimeInterface::class || is_subclass_of($class, DateTimeInterface::class)) {
            return;
        }
        $seen[$class] = true;
        $ref = new ReflectionClass($class);
        if ($ref->isInterface() || $ref->isAbstract()) {
            throw self::undecodable($where . ': ' . $class . ' is an interface or abstract class');
        }
        if ($ref->implementsInterface(\JsonSerializable::class)) {
            throw self::undecodable($where . ': ' . $class . ' is JsonSerializable');
        }
        foreach (SchemaDeriver::dtoProperties($ref) as $prop) {
            self::walkNode(self::node($prop), $ref->getShortName() . '::$' . $prop->getName(), $seen);
        }
    }

    private static function walkNode(array $node, string $where, array $seen): void {
        switch ($node['kind']) {
            case 'untyped':
                throw self::undecodable($where . ': untyped (declare the element type, e.g. @var Item[])');
            case 'class':
                self::walkClass($node['name'], $where, $seen);
                return;
            case 'list':
            case 'map':
                self::walkNode($node['of'], $where . '[]', $seen);
                return;
            case 'union':
                foreach ($node['of'] as $n) {
                    self::walkNode($n, $where, $seen);
                }
                return;
            case 'shape':
                foreach ($node['fields'] as $name => $field) {
                    self::walkNode($field['type'], $where . '.' . $name, $seen);
                }
                return;
        }
    }

    private static function undecodable(string $message): WinterException {
        return new WinterException('Event cannot be stored for a durable listener: ' . $message)
            ->withWinterErrorCode(EventError::ENCODE_FAILED);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     * @throws WinterException WINTER-EVENT-0008
     */
    public static function decode(string $class, string $json): object {
        try {
            $data = json_decode($json, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw self::fail($class . ': payload is not valid JSON');
        }
        return self::object($class, $data, $class, 0);
    }

    private static function object(string $class, mixed $data, string $where, int $depth): object {
        if ($depth > self::MAX_DEPTH) {
            throw self::fail($where . ': nested too deep');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw self::fail($where . ': expected an object');
        }
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract() || $ref->isInterface() || $ref->isEnum()) {
            throw self::fail($where . ': ' . $class . ' cannot be instantiated');
        }
        $obj = $ref->newInstanceWithoutConstructor();
        foreach (SchemaDeriver::dtoProperties($ref) as $jsonName => $prop) {
            $at = $ref->getShortName() . '::$' . $prop->getName();
            if (array_key_exists($jsonName, $data)) {
                $prop->setValue($obj, self::value(self::node($prop), $data[$jsonName], $at, $depth + 1));
                continue;
            }
            [$has, $default] = self::promotedDefault($prop);
            if ($has) {
                $prop->setValue($obj, $default);
            } elseif (!$prop->isPromoted() && $prop->hasDefaultValue()) {
                // already set by newInstanceWithoutConstructor()
            } elseif ($prop->getType() === null || $prop->getType()->allowsNull()) {
                $prop->setValue($obj, null);
            } else {
                throw self::fail($at . ': missing');
            }
        }
        // Non-public properties without #[JsonProperty] are not in the JSON;
        // give the promoted ones their constructor default when there is one.
        foreach ($ref->getProperties() as $prop) {
            if (!$prop->isStatic() && $prop->isPromoted() && !$prop->isInitialized($obj)) {
                [$has, $default] = self::promotedDefault($prop);
                if ($has) {
                    $prop->setValue($obj, $default);
                }
            }
        }
        return $obj;
    }

    /** Declared type of a property: PHP type, refined by @var or the promoting constructor's @param. */
    private static function node(ReflectionProperty $prop): array {
        $class = $prop->getDeclaringClass();
        $php = $prop->getType() !== null
            ? SchemaDeriver::nodeFromReflection($prop->getType(), $class)
            : ['kind' => 'untyped'];
        $docType = PhpDocTypeParser::varTag($prop->getDocComment())['type'] ?? null;
        if ($docType === null && $prop->isPromoted()) {
            $docType = PhpDocTypeParser::params($class->getConstructor()?->getDocComment() ?: false)[$prop->getName()]['type'] ?? null;
        }
        $doc = $docType !== null ? PhpDocTypeParser::parse($docType, $class) : null;
        return SchemaDeriver::mergeNodes($php, $doc);
    }

    private static function value(array $node, mixed $v, string $at, int $depth): mixed {
        switch ($node['kind']) {
            case 'null':
                if ($v !== null) {
                    throw self::fail($at . ': expected null');
                }
                return null;
            case 'untyped':
                return $v; // a JSON value: scalars and arrays only, never an object
            case 'scalar':
                return self::scalar($node['name'], $v, $at);
            case 'union':
                if ($v === null) {
                    foreach ($node['of'] as $n) {
                        if ($n['kind'] === 'null' || $n['kind'] === 'untyped') {
                            return null;
                        }
                    }
                    throw self::fail($at . ': null not allowed');
                }
                foreach ($node['of'] as $n) {
                    if ($n['kind'] === 'null') {
                        continue;
                    }
                    try {
                        return self::value($n, $v, $at, $depth);
                    } catch (WinterException) {
                        // try the next member
                    }
                }
                throw self::fail($at . ': matches no type of the union');
            case 'list':
                if (!is_array($v) || !array_is_list($v)) {
                    throw self::fail($at . ': expected a list');
                }
                return array_map(fn($item) => self::value($node['of'], $item, $at . '[]', $depth + 1), $v);
            case 'map':
                if (!is_array($v)) {
                    throw self::fail($at . ': expected an object');
                }
                $out = [];
                foreach ($v as $k => $item) {
                    $out[$k] = self::value($node['of'], $item, $at . '[]', $depth + 1);
                }
                return $out;
            case 'shape':
                if (!is_array($v)) {
                    throw self::fail($at . ': expected an object');
                }
                $out = [];
                foreach ($node['fields'] as $name => $field) {
                    if (array_key_exists($name, $v)) {
                        $out[$name] = self::value($field['type'], $v[$name], $at . '.' . $name, $depth + 1);
                    } elseif (empty($field['optional'])) {
                        throw self::fail($at . '.' . $name . ': missing');
                    }
                }
                return $out;
            case 'class':
                return self::classValue($node['name'], $v, $at, $depth);
        }
        throw self::fail($at . ': unsupported type');
    }

    private static function scalar(string $name, mixed $v, string $at): mixed {
        return match (true) {
            $name === 'int' && is_int($v) => $v,
            $name === 'float' && (is_int($v) || is_float($v)) => (float)$v,
            $name === 'string' && is_string($v) => $v,
            $name === 'bool' && is_bool($v) => $v,
            default => throw self::fail($at . ': expected ' . $name),
        };
    }

    private static function classValue(string $class, mixed $v, string $at, int $depth): mixed {
        if (is_subclass_of($class, BackedEnum::class)) {
            $case = (is_int($v) || is_string($v)) ? $class::tryFrom($v) : null;
            if ($case === null) {
                throw self::fail($at . ': not a case of ' . $class);
            }
            return $case;
        }
        if (is_subclass_of($class, UnitEnum::class)) {
            foreach ($class::cases() as $case) {
                if ($case->name === $v) {
                    return $case;
                }
            }
            throw self::fail($at . ': not a case of ' . $class);
        }
        if ($class === DateTimeInterface::class || is_subclass_of($class, DateTimeInterface::class)) {
            if (!is_string($v)) {
                throw self::fail($at . ': expected a date string');
            }
            $target = ($class === DateTimeInterface::class || (new ReflectionClass($class))->isInterface())
                ? DateTimeImmutable::class : $class;
            try {
                return new $target($v);
            } catch (Throwable) {
                throw self::fail($at . ': not a date');
            }
        }
        if (!class_exists($class)) {
            throw self::fail($at . ': ' . $class . ' is not a class');
        }
        return self::object($class, $v, $at, $depth + 1);
    }

    /** @return array{0: bool, 1: mixed} */
    private static function promotedDefault(ReflectionProperty $prop): array {
        if (!$prop->isPromoted()) {
            return [false, null];
        }
        foreach ($prop->getDeclaringClass()->getConstructor()?->getParameters() ?? [] as $param) {
            if ($param->getName() === $prop->getName()) {
                return $param->isDefaultValueAvailable() ? [true, $param->getDefaultValue()] : [false, null];
            }
        }
        return [false, null];
    }

    private static function fail(string $message): WinterException {
        return new WinterException('Cannot decode event: ' . $message)->withWinterErrorCode(EventError::DECODE_FAILED);
    }
}
