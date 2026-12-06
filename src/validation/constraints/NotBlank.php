<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\validation\ConstraintContext;

/**
 * Not null and, for strings, at least one non-whitespace character
 * (Unicode \s). Invalid UTF-8 is a violation. (2.4+)
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class NotBlank extends AbstractConstraint {

    public function __construct(string $message = 'must not be blank', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return preg_match('/\S/u', $value) === 1;
        }
        return true;
    }

    public function getCode(): string {
        return 'NotBlank';
    }
}
