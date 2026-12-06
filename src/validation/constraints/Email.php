<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\validation\ConstraintContext;

/** filter_var(FILTER_VALIDATE_EMAIL) and at most 254 bytes. Null is valid. (2.4+) */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Email extends AbstractConstraint {

    const MAX_BYTES = 254;

    public function __construct(string $message = 'must be a well-formed email address', array $groups = []) {
        parent::__construct($message, $groups);
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null) {
            return true;
        }
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_BYTES) {
            return false;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function getCode(): string {
        return 'Email';
    }
}
