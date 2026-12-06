<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\validation\ConstraintContext;

/** The value must not be null (an uninitialized property counts as null). (2.4+) */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class NotNull extends AbstractConstraint {

    public function __construct(string $message = 'must not be null', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        return $value !== null;
    }

    public function getCode(): string {
        return 'NotNull';
    }
}
