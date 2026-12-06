<?php
declare(strict_types=1);

namespace dev\winterframework\validation\meta;

use dev\winterframework\validation\Constraint;
use ReflectionProperty;

/** Immutable constraint metadata of one property, built once per class. */
final class PropertyConstraints {

    /**
     * @param Constraint[] $constraints in declaration order
     * @param string $listClass element class of a #[JsonProperty(listClass:)] list, '' when unknown
     */
    public function __construct(
        public readonly ReflectionProperty $property,
        public readonly string $externalName,
        public readonly array $constraints,
        public readonly bool $cascade,
        public readonly string $listClass = ''
    ) {
    }
}
