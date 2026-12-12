<?php

declare(strict_types=1);

namespace dev\winterframework\reflection;

use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\ObjectMapper;
use dev\winterframework\paxb\XmlObjectMapper;
use dev\winterframework\reflection\ref\ReflectionRegistry;
use dev\winterframework\reflection\ref\RefProperty;
use dev\winterframework\reflection\support\ParameterType;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\type\ArrayList;
use dev\winterframework\type\FloatList;
use dev\winterframework\type\IntegerList;
use dev\winterframework\type\StringList;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Throwable;
use TypeError;
use dev\winterframework\exception\code\BindError;
use dev\winterframework\exception\builtin\WinterTypeError;

class ObjectCreator {
    use ObjectPropertySetter;

    /** Bound on cached binding plans; the map is dropped and rebuilt past it. */
    public const MAX_BINDING_PLANS = 2048;

    /**
     * Per-class binding plans, built once per worker from reflection: the
     * non-static properties in declaration order, each with its initialized
     * #[JsonProperty] (read-only after init()) and its ParameterType. Keyed
     * by class name, which comes from declared types, never from request data.
     *
     * @var array<string, list<array{0: ReflectionProperty, 1: bool, 2: ?JsonProperty, 3: ParameterType}>>
     */
    private static array $bindingPlans = [];

    protected static function getClass(string|object $classOrObj): ReflectionClass {
        $class = is_object($classOrObj) ? $classOrObj::class : $classOrObj;
        return ReflectionRegistry::getClass($class);
    }

    public static function createObject(string $class, string|array $props, string $parentName = ''): object {
        if (is_array($props) && is_a($class, ArrayList::class, true)) {
            return self::createList($class, $props, $parentName);
        }

        $ref = self::getClass($class);

        try {
            if (is_scalar($props)) {
                return $ref->newInstance($props);
            } else {
                $obj = $ref->newInstance();
            }
        } catch (ReflectionException $e) {
            throw new WinterException('Could not create object of class ' . $class, 0, $e)
                ->withWinterErrorCode(BindError::OBJECT_CREATE_FAILED);
        }
        return self::mapObject($obj, $props, $ref, $parentName);
    }

    /**
     * Build a typed list (e.g. StringList, IntegerList) from array values.
     * Elements are coerced with the same rules as scalar properties:
     * int/float become strings for StringList, numeric strings become
     * integers for IntegerList. Anything else raises a TypeError.
     */
    public static function createList(string $class, array $values, string $parentName = ''): ArrayList {
        $out = [];
        foreach ($values as $value) {
            if (is_a($class, StringList::class, true)) {
                if (is_string($value)) {
                    $out[] = $value;
                } else if (is_int($value) || is_float($value)) {
                    $out[] = strval($value);
                } else {
                    throw new WinterTypeError(
                        'Property "' . $parentName . '" accepts list of strings only, '
                        . 'for the object ' . $class
                    )->withWinterErrorCode(BindError::LIST_ITEM_TYPE);
                }
            } else if (is_a($class, FloatList::class, true)) {
                if (is_float($value)) {
                    $out[] = $value;
                } else if (is_int($value)) {
                    $out[] = (float)$value;
                } else if (is_string($value) && is_numeric($value)) {
                    $out[] = (float)($value + 0);
                } else {
                    throw new WinterTypeError(
                        'Property "' . $parentName . '" accepts list of floats only, '
                        . 'for the object ' . $class
                    )->withWinterErrorCode(BindError::LIST_ITEM_TYPE);
                }
            } else if (is_a($class, IntegerList::class, true)) {
                if (is_int($value)) {
                    $out[] = $value;
                } else if (is_string($value) && is_numeric($value)) {
                    $num = $value + 0;
                    if (!is_int($num)) {
                        throw new WinterTypeError(
                            'Property "' . $parentName . '" accepts list of integers only, '
                            . 'for the object ' . $class
                        )->withWinterErrorCode(BindError::LIST_ITEM_TYPE);
                    }
                    $out[] = $num;
                } else {
                    throw new WinterTypeError(
                        'Property "' . $parentName . '" accepts list of integers only, '
                        . 'for the object ' . $class
                    )->withWinterErrorCode(BindError::LIST_ITEM_TYPE);
                }
            } else {
                $out[] = $value;
            }
        }

        return $class::ofArray($out);
    }

    public static function mapObject(object $obj, string|array $props, ?ReflectionClass $ref = null, string $parentName = ''): object {
        if (!$ref) {
            $ref = self::getClass($obj);
        }

        foreach (self::bindingPlan($ref) as [$refProp, $hasAttr, $cachedAttr, $propType]) {
            $extName = $refProp->getName();
            // Reset per property: a previous property's #[JsonProperty]
            // rules must not validate this one.
            $attr = null;
            $fqdn = $extName;

            if ($hasAttr) {
                $gotValue = false;
                /** @var JsonProperty $attr */
                $attr = null;
                try {
                    // A plan entry without a cached attribute failed to
                    // build: rebuild it so the same error is raised again.
                    $attr = $cachedAttr ?? self::buildJsonProperty($refProp);
                    if (is_array($attr->name)) {
                        foreach ($attr->name as $alias) {
                            $extName = $alias;
                            if (array_key_exists($extName, $props)) {
                                if (isset($props[$extName]) || $attr->isNillable()) {
                                    $gotValue = true;
                                    break;
                                }
                            }
                        }
                    } else {
                        $extName = $attr->name;
                    }

                    $fqdn = $extName;
                    if (!empty($fqdn) && !empty($parentName)) {
                        $fqdn = $parentName . '.' . $extName;
                    }

                    if (!$gotValue && $attr->isRequired() && !isset($props[$extName])) {
                        throw new InvalidSyntaxException(
                            'Property "' . $fqdn . '" is Required, for the object ' . $ref->getName()
                        )->withWinterErrorCode(BindError::REQUIRED_PROPERTY_MISSING);
                    }

                    if (isset($props[$extName])) {

                        if ($attr->isList()) {
                            if (!is_array($props[$extName])) {
                                throw new InvalidSyntaxException(
                                    'Property "' . $fqdn . '" accepts list of values only, for the object ' . $ref->getName()
                                )->withWinterErrorCode(BindError::LIST_EXPECTED);
                            }
                            $list = [];
                            foreach ($props[$extName] as $value) {
                                $list[] = ObjectCreator::createObject($attr->getListClass(), $value, $fqdn);
                            }
                            $props[$extName] = $list;
                        } else if ($attr->isObject()) {
                            $props[$extName] = ObjectCreator::createObject($attr->getObjectClass(), $props[$extName], $fqdn);
                        }
                    }
                } catch (InvalidSyntaxException $ex) {
                    throw $ex;
                } catch (Throwable $e) {
                    throw new InvalidSyntaxException(
                        'Invalid JsonProperty on property ' . $extName . ', for the object' . $ref->getName(),
                        0,
                        $e
                    )->withWinterErrorCode(BindError::INVALID_JSON_PROPERTY);
                }
            }

            if (isset($props[$extName])) {
                if (isset($attr)) {
                    $err = $attr->validate($fqdn, $props[$extName]);
                    if ($err) {
                        throw new InvalidSyntaxException($err)
                            ->withWinterErrorCode(BindError::PROPERTY_VALIDATION_FAILED);
                    }
                }
                self::doSetObjectProperty($refProp, $obj, $props[$extName], ObjectMapper::SOURCE_ARRAY, $propType);
            }
        }

        return $obj;
    }

    /**
     * @return list<array{0: ReflectionProperty, 1: bool, 2: ?JsonProperty, 3: ParameterType}>
     */
    private static function bindingPlan(ReflectionClass $ref): array {
        $class = $ref->getName();
        if (isset(self::$bindingPlans[$class])) {
            return self::$bindingPlans[$class];
        }

        $plan = [];
        foreach ($ref->getProperties() as $refProp) {
            // Static properties are class-wide state shared by every request
            // in the worker; request data must never write them.
            if ($refProp->isStatic()) {
                continue;
            }
            $hasAttr = count($refProp->getAttributes(JsonProperty::class)) > 0;
            $attr = null;
            if ($hasAttr) {
                try {
                    $attr = self::buildJsonProperty($refProp);
                } catch (Throwable) {
                    // Left uncached: mapObject() rebuilds it and reports the
                    // failure exactly as before, on every call.
                    $attr = null;
                }
            }
            $plan[] = [$refProp, $hasAttr, $attr, ParameterType::fromType($refProp->getType())];
        }

        if (count(self::$bindingPlans) >= self::MAX_BINDING_PLANS) {
            self::$bindingPlans = [];
        }
        return self::$bindingPlans[$class] = $plan;
    }

    private static function buildJsonProperty(ReflectionProperty $refProp): JsonProperty {
        /** @var JsonProperty $attr */
        $attr = $refProp->getAttributes(JsonProperty::class)[0]->newInstance();
        $attr->init(RefProperty::getInstance($refProp));
        return $attr;
    }

    /** Number of cached binding plans (for tests and diagnostics). */
    public static function bindingPlanCount(): int {
        return count(self::$bindingPlans);
    }

    /** Drops every cached binding plan (tests, class reloads). */
    public static function clearBindingPlans(): void {
        self::$bindingPlans = [];
    }

    public static function createObjectXml(string $className, string $xml): object {
        $mapper = new XmlObjectMapper();

        return $mapper->readValue($xml, $className);
    }
}
