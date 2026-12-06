<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

/**
 * A validation rule carried by an attribute (2.4+). Implementations must be
 * stateless: one instance is shared by every request in the worker.
 *
 * The checked value reaches isValid() only, and that returns a boolean:
 * neither the code nor the message can depend on the value, so a rejected
 * value is never echoed to clients or logs.
 */
interface Constraint {
    /** True when $value satisfies the rule. Null handling is the constraint's own decision. */
    public function isValid(mixed $value, ConstraintContext $ctx): bool;

    /**
     * Stable machine code, sent to clients and used as a metric label. It is a
     * constant of the constraint and never depends on the checked value.
     * Must match /^[A-Z][A-Za-z0-9]{0,31}(\.[a-z][A-Za-z0-9]{0,31})?$/ (checked at boot).
     */
    public function getCode(): string;

    /**
     * Message template. Placeholders: {min}, {max} (the attribute's own
     * arguments), {name} (field name). It never depends on the checked value.
     */
    public function getMessage(): string;

    /** @return string[] groups this constraint belongs to; [] = Groups::DEFAULT */
    public function getGroups(): array;
}
