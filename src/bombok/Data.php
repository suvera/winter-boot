<?php

/** @noinspection PhpUnused */

declare(strict_types=1);

namespace dev\winterframework\bombok;

use BadMethodCallException;
use InvalidArgumentException;
use ReflectionException;
use ReflectionObject;
use dev\winterframework\exception\code\TypeAssertError;
use dev\winterframework\exception\builtin\WinterBadMethodCallException;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;

trait Data {
    private ReflectionObject $reflection;

    public final function __call(string $name, mixed $arguments): mixed {
        $prefix = substr($name, 0, 3);
        if ($prefix === 'get' || $prefix === 'set') {

            if (!isset($this->reflection)) {
                $this->reflection = new ReflectionObject($this);
            }

            $field = substr($name, 3);
            $field[0] = strtolower($field[0]);

            try {
                $property = $this->reflection->getProperty($field);
            }
            /** @noinspection PhpUnusedLocalVariableInspection */
            catch (ReflectionException $e) {
                $property = null;
            }

            if (!$property) {
                throw new WinterBadMethodCallException('Method ' . $name . ' does not exist on class ' . static::class)
                    ->withWinterErrorCode(TypeAssertError::DATA_METHOD_NOT_FOUND);
            }

            if ($prefix === 'set') {
                if (!is_array($arguments) || count($arguments) != 1) {
                    throw new WinterBadMethodCallException('Setter Method ' . $name . ' must have one argument '
                        . ', on class ' . static::class)->withWinterErrorCode(TypeAssertError::DATA_SETTER_ARGUMENTS);
                }

                /** @var \ReflectionNamedType $type */
                $type = $property->getType();
                if ($type && !($type->allowsNull() && is_null($arguments[0]))) {
                    $expected = $type->getName();
                    $actual = gettype($arguments[0]);

                    if ($actual === 'object') {
                        $actual = get_class($arguments[0]);
                    } else if ($actual === 'integer') {
                        $actual = 'int';
                    } else if ($actual === 'boolean') {
                        $actual = 'bool';
                    } else if ($actual === 'double') {
                        $actual = 'float';
                    }

                    if ($actual !== $expected) {
                        throw new WinterInvalidArgumentException('Data type passed to Setter method ' . $name
                            . ' must have be of type ' . $expected . ' but got ' . $actual
                            . ', on class ' . static::class)->withWinterErrorCode(TypeAssertError::DATA_SETTER_TYPE);
                    }
                }

                $this->$field = $arguments[0];
                return null;
            } else {
                if (is_array($arguments) && count($arguments) > 0) {
                    throw new WinterBadMethodCallException('Getter method ' . $name . ' must not value any arguments '
                        . ', on class ' . static::class)->withWinterErrorCode(TypeAssertError::DATA_GETTER_ARGUMENTS);
                }
                return $this->$field;
            }
        }

        throw new WinterBadMethodCallException('Method ' . $name . ' does not exist on class ' . static::class)
            ->withWinterErrorCode(TypeAssertError::DATA_METHOD_NOT_FOUND);
    }
}
