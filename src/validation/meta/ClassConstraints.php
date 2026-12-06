<?php
declare(strict_types=1);

namespace dev\winterframework\validation\meta;

/** Immutable constraint metadata of one class: its constrained or cascading properties. */
final class ClassConstraints {

    /** @param PropertyConstraints[] $properties */
    public function __construct(
        public readonly string $className,
        public readonly array $properties
    ) {
    }
}
