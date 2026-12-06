<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\stereotype;

use Attribute;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\type\TypeAssert;
use ReflectionNamedType;
use Throwable;
use dev\winterframework\exception\code\RetryError;

/**
 * Fallback used when the retries of a #[Retryable] method on the same class
 * are exhausted (2.4+): recover(TheException $e, ...the original args).
 * Matched at boot by FallbackMethodResolver.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Recover implements StereoType {
    public function __construct() {
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);
        self::check($ref->getDelegate());
    }

    public static function check(\ReflectionMethod $m): void {
        $where = $m->getDeclaringClass()->getName() . '::' . $m->getName();
        if ($m->isStatic() || $m->isPrivate() || $m->isAbstract() || $m->isConstructor()) {
            throw new AnnotationException('#[Recover] must be a public or protected, non-static method: ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_RECOVER);
        }
        $params = $m->getParameters();
        $first = $params[0] ?? null;
        $type = $first?->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()
            || !is_a($type->getName(), Throwable::class, true)) {
            throw new AnnotationException('#[Recover] first parameter must be typed Throwable or a subclass: ' . $where)
                ->withWinterErrorCode(RetryError::INVALID_RECOVER);
        }
    }
}
