<?php
declare(strict_types=1);

namespace dev\winterframework\actuator\stereotype;

use Attribute;
use dev\winterframework\actuator\HealthIndicator;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\type\TypeAssert;
use TypeError;
use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\builtin\WinterTypeError;

#[Attribute(Attribute::TARGET_CLASS)]
class HealthInformer implements StereoType {

    public function __construct() {
    }

    public function init(object $ref): void {
        /** @var RefKlass $ref */
        TypeAssert::typeOf($ref, RefKlass::class);

        if (!$ref->implementsInterface(HealthIndicator::class)) {
            throw new WinterTypeError('HealthInformer class '
                . ReflectionUtil::getFqName($ref)
                . ' must implement InfoContributor')->withWinterErrorCode(AttrError::MUST_IMPLEMENT_INTERFACE);
        }
    }
}