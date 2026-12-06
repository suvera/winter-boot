<?php
/** @noinspection PhpUnused */
declare(strict_types=1);

namespace dev\winterframework\type;

use dev\winterframework\exception\IllegalStateException;
use TypeError;
use dev\winterframework\exception\code\TypeAssertError;
use dev\winterframework\exception\builtin\WinterTypeError;

final class TypeAssert {
    private static array $SCALAR_TYPES = [
        'bool' => 'bool',
        'int' => 'int',
        'float' => 'float',
        'string' => 'string',

        // gettype() has BC values
        'boolean' => 'boolean',
        'double' => 'double',
        'integer' => 'integer'
    ];

    /*
     *  mixed is equivalent to the union type
     *         array|bool|callable|int|float|object|resource|string|null
     *
     */
    public static function string(mixed $value, string $msg = '') {
        if (!is_string($value)) {
            throw new WinterTypeError("Expected data type String, but got " . gettype($value) . $msg)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function integer(mixed $value, string $msg = '') {
        if (!is_int($value)) {
            throw new WinterTypeError("Expected data type Integer, but got " . gettype($value) . $msg)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function boolean(mixed $value) {
        if (!is_bool($value)) {
            throw new WinterTypeError("Expected data type Boolean, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function float(mixed $value) {
        if (!is_float($value)) {
            throw new WinterTypeError("Expected data type Float, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function scalar(mixed $value) {
        if (!is_string($value) && !is_bool($value) && !is_float($value) && !is_int($value)) {
            throw new WinterTypeError("Expected data type Scalar, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function isScalarName(string $typeName, string $prefix = '') {
        if (!isset(self::$SCALAR_TYPES[$typeName])) {
            throw new WinterTypeError($prefix . "Expected data type Scalar, but got " . $typeName)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function isScalarOrArrayName(string $typeName, string $prefix = '') {
        if ($typeName !== 'array' && !isset(self::$SCALAR_TYPES[$typeName])) {
            throw new WinterTypeError($prefix . "Expected data type Scalar or Array, but got " . $typeName)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function positiveInteger(mixed $value) {
        self::integer($value);

        if ($value < 0) {
            throw new WinterTypeError("Expected data type Positive Integer ( >= 0), but got " . $value)
                ->withWinterErrorCode(TypeAssertError::NUMBER_OUT_OF_RANGE);
        }
    }

    public static function positiveNoZeroInteger(mixed $value, string $msg = '') {
        self::integer($value);

        if ($value <= 0) {
            throw new WinterTypeError($msg ? $msg : "Expected data type Positive Integer ( > 0), but got " . $value)
                ->withWinterErrorCode(TypeAssertError::NUMBER_OUT_OF_RANGE);
        }
    }

    public static function negativeInteger(mixed $value) {
        self::integer($value);

        if ($value > 0) {
            throw new WinterTypeError("Expected data type Negative Integer ( <= 0), but got " . $value)
                ->withWinterErrorCode(TypeAssertError::NUMBER_OUT_OF_RANGE);
        }
    }

    public static function negativeNoZeroInteger(mixed $value) {
        self::integer($value);

        if ($value >= 0) {
            throw new WinterTypeError("Expected data type Negative Integer ( < 0), but got " . $value)
                ->withWinterErrorCode(TypeAssertError::NUMBER_OUT_OF_RANGE);
        }
    }

    public static function callable(mixed $value) {
        if (!is_callable($value)) {
            throw new WinterTypeError("Expected data type Callable, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function array(mixed $value, string $msg = '') {
        if (!is_array($value)) {
            throw new WinterTypeError("Expected data type Array, but got " . gettype($value) . $msg)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function stringArray(array $value, string $msg = '') {
        array_walk($value, function ($val, $idx, $msg) {
            self::string($val, $msg);
        }, $msg);
    }

    /** @noinspection PhpUnusedParameterInspection */
    public static function intArray(array $value, string $msg = '') {
        array_walk($value, function ($val, $idx, $msg) {
            self::integer($val, $msg);
        });
    }

    public static function object(mixed $value) {
        if (!is_object($value)) {
            throw new WinterTypeError("Expected data type Array, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function null(mixed $value) {
        if (!is_null($value)) {
            throw new WinterTypeError("Expected data type Array, but got " . gettype($value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function typeOf(mixed $value, string ...$classNames) {
        foreach ($classNames as $className) {
            if ($value instanceof $className) {
                return;
            }
        }

        throw new WinterTypeError("Expected data type is one of " . implode(', ', $classNames)
            . ", but got " . (is_object($value::class) ? $value::class : $value))
            ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
    }

    public static function objectOf(object $value, string $className) {
        if (!$value instanceof $className) {
            throw new WinterTypeError("Expected data type " . $className . ", but got " . (is_object($value::class) ? $value::class : $value))
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function objectOfIsA(string $value, string $className, string $msg = '') {
        if (!is_a($value, $className, true)) {
            throw new WinterTypeError($msg ? $msg : "Expected data type " . $className . ", but got " . $value)
                ->withWinterErrorCode(TypeAssertError::TYPE_MISMATCH);
        }
    }

    public static function notEmpty(string $name, mixed $value, string $msg = '') {
        if (!isset($value) || empty($value)) {
            throw new WinterTypeError($msg ? $msg : "Parameter '$name' value cannot be empty")
                ->withWinterErrorCode(TypeAssertError::VALUE_EMPTY);
        }
    }

    public static function arrayItemNotEmpty(array $array, string|int $key, string $msg = '') {
        if (!isset($array[$key]) || empty($array[$key])) {
            throw new WinterTypeError($msg ? $msg : "Array must contain '$key'")
                ->withWinterErrorCode(TypeAssertError::KEY_MISSING);
        }
    }

    public static function arrayItemNotSet(array $array, string|int $key, string $msg = '') {
        if (!isset($array[$key])) {
            throw new WinterTypeError($msg ? $msg : "Array item '$key' must be set")
                ->withWinterErrorCode(TypeAssertError::KEY_MISSING);
        }
    }

    public static function notNull(string $name, mixed $value, string $msg = '') {
        if (empty($value)) {
            throw new WinterTypeError($msg ? $msg : "Parameter '$name' value cannot be Null")
                ->withWinterErrorCode(TypeAssertError::VALUE_NULL);
        }
    }

    public static function state(bool $expression, string $message) {
        if (!$expression) {
            throw new IllegalStateException($message)->withWinterErrorCode(TypeAssertError::STATE_ASSERTION_FAILED);
        }
    }
}