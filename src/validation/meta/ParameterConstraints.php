<?php
declare(strict_types=1);

namespace dev\winterframework\validation\meta;

use dev\winterframework\validation\Constraint;

/**
 * Constraint metadata of one method parameter (route or service method).
 * $name is the wire name reported in violations, $variableName the PHP
 * parameter name the value is bound to.
 */
final class ParameterConstraints {

    /** @param Constraint[] $constraints */
    public function __construct(
        public readonly string $name,
        public readonly string $variableName,
        public readonly int $position,
        public readonly string $in,
        public readonly array $constraints,
        public readonly bool $cascade,
        public readonly bool $isBody = false
    ) {
    }

    /** A copy with only the given constraints (one validation phase). */
    public function withConstraints(array $constraints): self {
        return new self($this->name, $this->variableName, $this->position, $this->in, $constraints, $this->cascade, $this->isBody);
    }
}
