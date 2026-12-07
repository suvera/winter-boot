<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\test;

use Attribute;
use dev\winterframework\exception\code\TestError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\type\TypeAssert;

/**
 * 2.4+: a test double. On a class in a namespace the test starter scans, it
 * becomes the bean for $replaces (a class or interface) and, when given,
 * the bean named $name, before any bean is built. Allowed only in a boot
 * started by WinterTestApplication; anywhere else it stops startup.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class TestBean implements StereoType {

    /** @param class-string $replaces */
    public function __construct(public string $replaces, public string $name = '') {
    }

    public function init(object $ref): void {
        /** @var RefKlass $ref */
        TypeAssert::typeOf($ref, RefKlass::class);
        if (trim($this->replaces) === '' || !$ref->isInstantiable()) {
            throw new WinterException('#[TestBean] on ' . $ref->getName() . ' needs replaces: and an instantiable class')
                ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
        }
        if (!class_exists($this->replaces) && !interface_exists($this->replaces)) {
            throw new WinterException('#[TestBean] on ' . $ref->getName() . ' replaces unknown type ' . $this->replaces)
                ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
        }
        if (!is_a($ref->getName(), $this->replaces, true)) {
            throw new WinterException('#[TestBean] ' . $ref->getName() . ' is not a ' . $this->replaces)
                ->withWinterErrorCode(TestError::OVERRIDE_INVALID);
        }
    }
}
