<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use Countable;
use dev\winterframework\validation\ConstraintContext;

/** Not null, not '' and not [] / an empty Countable. (2.4+) */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class NotEmpty extends AbstractConstraint {

    public function __construct(string $message = 'must not be empty', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }
        if ($value instanceof Countable) {
            return count($value) > 0;
        }
        return true;
    }

    public function getCode(): string {
        return 'NotEmpty';
    }
}
