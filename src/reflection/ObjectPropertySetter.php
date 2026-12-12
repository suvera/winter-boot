<?php
declare(strict_types=1);

namespace dev\winterframework\reflection;

use dev\winterframework\exception\NullPointerException;
use dev\winterframework\io\ObjectMapper;
use dev\winterframework\reflection\ref\RefProperty;
use dev\winterframework\reflection\support\ParameterType;
use ReflectionProperty;
use Throwable;
use TypeError;
use dev\winterframework\exception\code\BindError;
use dev\winterframework\exception\builtin\WinterTypeError;

trait ObjectPropertySetter {

    protected static function doSetObjectProperty(
        RefProperty|ReflectionProperty $property,
        object $obj,
        mixed $value,
        int $source = ObjectMapper::SOURCE_ARRAY,
        ?ParameterType $propertyType = null
    ): void {
        // Callers with a cached binding plan pass the property's type.
        $propertyType ??= ParameterType::fromType($property->getType());

        try {
            $property->setValue($obj, $propertyType->castValue(
                $value,
                $source,
                $property->hasDefaultValue() ? $property->getDefaultValue() : null
            ));
        } catch (NullPointerException $ex) {
            throw new NullPointerException('Property "'
                . ReflectionUtil::getFqName($property) . '" cannot be nullable at class '
                . ReflectionUtil::getFqName($property->getDeclaringClass()),
                0, $ex
            )->withWinterErrorCode(BindError::PROPERTY_NOT_NULLABLE);
        } catch (Throwable $e) {
            throw new WinterTypeError('Property "' . $property->getName() . '" at class '
                . ReflectionUtil::getFqName($property->getDeclaringClass()) . ': ' . $e->getMessage(),
                0, $e
            )->withWinterErrorCode(BindError::PROPERTY_SET_FAILED);
        }
    }
}