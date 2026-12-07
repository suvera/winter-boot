<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\exception\code\ValidError;

/**
 * Numeric range (int, float or numeric string), inclusive. Non-numeric
 * values (bool, NAN, INF, other strings) are violations; null is valid. (2.4+)
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Range extends AbstractConstraint {

    public function __construct(
        public int|float|null $min = null,
        public int|float|null $max = null,
        string $message = '',
        array $groups = []
    ) {
        if ($min !== null && $max !== null && $max < $min) {
            throw new InvalidSyntaxException('#[Range] needs min <= max')
                ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_DECLARATION);
        }
        if (($min !== null && is_float($min) && !is_finite($min)) || ($max !== null && is_float($max) && !is_finite($max))) {
            throw new InvalidSyntaxException('#[Range] bounds must be finite')
                ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_DECLARATION);
        }
        $this->customMessage = $message !== '';
        parent::__construct($message !== '' ? $message : self::boundsMessage(
            'must be ',
            $min !== null,
            $max !== null,
            'between {min} and {max}',
            'greater than or equal to {min}',
            'less than or equal to {max}'
        ), $groups);
    }

    public function getMessageVariant(): string {
        return self::boundsVariant($this->min !== null, $this->max !== null);
    }

    public function getMessageParameters(): array {
        $p = [];
        if ($this->min !== null) {
            $p['min'] = $this->min;
        }
        if ($this->max !== null) {
            $p['max'] = $this->max;
        }
        return $p;
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null) {
            return true;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== $value || !is_numeric($value)) {
                return false;
            }
            $value = $value + 0;
        }
        if (!is_int($value) && !is_float($value)) {
            return false;
        }
        if (is_float($value) && !is_finite($value)) {
            return false;
        }
        if ($this->min !== null && $value < $this->min) {
            return false;
        }
        if ($this->max !== null && $value > $this->max) {
            return false;
        }
        return true;
    }

    public function getCode(): string {
        return 'Range';
    }
}
