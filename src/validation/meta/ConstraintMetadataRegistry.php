<?php
declare(strict_types=1);

namespace dev\winterframework\validation\meta;

use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\validation\Constraint;
use dev\winterframework\validation\constraints\Valid;
use dev\winterframework\validation\DefaultValidator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Throwable;
use dev\winterframework\exception\code\ValidError;

/**
 * Builds and caches constraint metadata from attributes.
 *
 * The cache is keyed by class names from code (DTO types, #[Valid] targets,
 * runtime classes of cascaded objects), never by request data, so it is
 * bounded by the number of classes. Entries are immutable once stored;
 * building is pure reflection (no I/O, no yield), so two coroutines
 * computing the same class store equal values.
 */
final class ConstraintMetadataRegistry {

    const CODE_REGEX = '/^[A-Z][A-Za-z0-9]{0,31}(\.[a-z][A-Za-z0-9]{0,31})?$/';

    /** @var array<string, ClassConstraints|false> false = no constraints and no #[Valid] */
    private static array $byClass = [];

    /** @var array<string, bool> */
    private static array $mayReachCustom = [];

    /** Metadata of a class, or null when it declares no constraint and no #[Valid]. */
    public static function forClass(string $className): ?ClassConstraints {
        if (!array_key_exists($className, self::$byClass)) {
            self::$byClass[$className] = self::build($className) ?? false;
        }
        return self::$byClass[$className] ?: null;
    }

    /**
     * Whether validating an object of this class may run a custom
     * constraint: a custom constraint on any class statically reachable
     * through #[Valid], or a #[Valid] whose runtime class is open (a list
     * without listClass, an interface or a non-final class). Computed over
     * the whole reachable set, so cycles cannot hide a custom constraint.
     */
    public static function mayReachCustom(string $className): bool {
        if (isset(self::$mayReachCustom[$className])) {
            return self::$mayReachCustom[$className];
        }
        $result = false;
        foreach (self::reachable($className) as $meta) {
            foreach ($meta->properties as $prop) {
                foreach ($prop->constraints as $c) {
                    if (!DefaultValidator::isBuiltin($c)) {
                        $result = true;
                        break 3;
                    }
                }
                if ($prop->cascade) {
                    $target = self::cascadeTarget($prop);
                    if ($target === null || !self::isClosedClass($target)) {
                        $result = true;
                        break 2;
                    }
                }
            }
        }
        return self::$mayReachCustom[$className] = $result;
    }

    /**
     * Builds the metadata of a class and of every class statically
     * reachable from it through #[Valid] (declared property types and
     * JsonProperty listClass). Run at boot, so an invalid constraint
     * anywhere in a request DTO tree fails boot, not a request.
     *
     * @throws InvalidSyntaxException on an invalid constraint definition
     */
    public static function prebuild(string $className): void {
        self::reachable($className);
    }

    /** @return ClassConstraints[] metadata of the class and of every statically reachable #[Valid] target */
    private static function reachable(string $className): array {
        $out = [];
        $seen = [];
        $todo = [$className];
        while ($todo !== []) {
            $cls = array_pop($todo);
            if (isset($seen[$cls])) {
                continue;
            }
            $seen[$cls] = true;
            $meta = self::forClass($cls);
            if ($meta === null) {
                continue;
            }
            $out[] = $meta;
            foreach ($meta->properties as $prop) {
                if ($prop->cascade) {
                    $target = self::cascadeTarget($prop);
                    if ($target !== null && !isset($seen[$target])) {
                        $todo[] = $target;
                    }
                }
            }
        }
        return $out;
    }

    /** The statically known class a #[Valid] property cascades into, or null. */
    private static function cascadeTarget(PropertyConstraints $prop): ?string {
        return $prop->listClass !== '' ? $prop->listClass : self::declaredClass($prop->property);
    }

    /**
     * Constraints and #[Valid] of a parameter, or null when it has neither.
     *
     * @throws InvalidSyntaxException on an invalid constraint definition (boot)
     */
    public static function forParameter(
        ReflectionParameter $param,
        string $name,
        string $in,
        bool $isBody = false
    ): ?ParameterConstraints {
        $label = 'parameter "' . $param->getName() . '" of '
            . ($param->getDeclaringClass()?->getName() ?? '') . '::' . $param->getDeclaringFunction()->getName() . '()';
        $constraints = self::constraintsOf($param->getAttributes(), $label);
        $cascade = $param->getAttributes(Valid::class) !== [];
        if ($constraints === [] && !$cascade && !$isBody) {
            return null;
        }
        return new ParameterConstraints($name, $param->getName(), $param->getPosition(), $in, $constraints, $cascade, $isBody);
    }

    /**
     * Instantiates the Constraint attributes of a property or parameter and
     * checks their codes.
     *
     * @param ReflectionAttribute[] $attributes
     * @return Constraint[]
     */
    public static function constraintsOf(array $attributes, string $label): array {
        $out = [];
        foreach ($attributes as $attr) {
            $name = $attr->getName();
            if (!is_a($name, Constraint::class, true)) {
                continue;
            }
            try {
                /** @var Constraint $c */
                $c = $attr->newInstance();
            } catch (Throwable $e) {
                throw new InvalidSyntaxException('Invalid constraint #[' . $name . '] on ' . $label
                    . ': ' . $e->getMessage(), 0, $e)
                    ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_DECLARATION);
            }
            self::checkCode($c, $label);
            $out[] = $c;
        }
        return $out;
    }

    /** @throws InvalidSyntaxException when a code breaks the contract */
    public static function checkCode(Constraint $c, string $label): void {
        $code = $c->getCode();
        if (preg_match(self::CODE_REGEX, $code) !== 1) {
            throw new InvalidSyntaxException('Constraint ' . $c::class . ' on ' . $label
                . ' has an invalid code (must match ' . self::CODE_REGEX . ')')
                ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_CODE);
        }
        if (!DefaultValidator::isBuiltin($c) && in_array($code, DefaultValidator::BUILTIN_CODES, true)) {
            throw new InvalidSyntaxException('Constraint ' . $c::class . ' on ' . $label
                . ' reuses the built-in code "' . $code . '"')
                ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_CODE);
        }
    }

    /** Test hook: forget cached metadata. */
    public static function clear(): void {
        self::$byClass = [];
        self::$mayReachCustom = [];
    }

    private static function build(string $className): ?ClassConstraints {
        if (!class_exists($className) && !interface_exists($className)) {
            return null;
        }
        $ref = new ReflectionClass($className);
        $props = [];
        $seen = [];
        // Own properties first, then inherited private ones that getProperties() omits.
        for ($cls = $ref; $cls !== false; $cls = $cls->getParentClass()) {
            foreach ($cls->getProperties() as $prop) {
                if ($prop->isStatic()) {
                    continue;
                }
                $key = $prop->getDeclaringClass()->getName() . '::' . $prop->getName();
                if (isset($seen[$prop->getName()]) || isset($seen[$key])) {
                    continue;
                }
                $seen[$prop->getName()] = true;
                $seen[$key] = true;
                $meta = self::buildProperty($prop);
                if ($meta !== null) {
                    $props[] = $meta;
                }
            }
        }
        return $props === [] ? null : new ClassConstraints($className, $props);
    }

    private static function buildProperty(ReflectionProperty $prop): ?PropertyConstraints {
        $label = 'property ' . $prop->getDeclaringClass()->getName() . '::$' . $prop->getName();
        $constraints = self::constraintsOf($prop->getAttributes(), $label);
        $cascade = $prop->getAttributes(Valid::class) !== [];
        if ($constraints === [] && !$cascade) {
            return null;
        }
        $external = $prop->getName();
        $listClass = '';
        $json = $prop->getAttributes(JsonProperty::class);
        if ($json !== []) {
            $args = $json[0]->getArguments();
            $name = $args['name'] ?? $args[0] ?? '';
            if (is_array($name)) {
                $name = $name[0] ?? '';
            }
            if (is_string($name) && $name !== '') {
                $external = $name;
            }
            $list = $args['listClass'] ?? $args[3] ?? '';
            if (is_string($list)) {
                $listClass = $list;
            }
        }
        return new PropertyConstraints($prop, $external, $constraints, $cascade, $listClass);
    }

    private static function declaredClass(ReflectionProperty $prop): ?string {
        $type = $prop->getType();
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $type->getName();
        }
        return null;
    }

    private static function isClosedClass(string $className): bool {
        if (!class_exists($className)) {
            return false;
        }
        $ref = new ReflectionClass($className);
        return $ref->isFinal() || $ref->isEnum();
    }
}
