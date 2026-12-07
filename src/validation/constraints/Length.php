<?php
declare(strict_types=1);

namespace dev\winterframework\validation\constraints;

use Attribute;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\validation\ConstraintContext;
use dev\winterframework\exception\code\ValidError;

/**
 * String length in characters (UTF-8, mb_strlen), inclusive. Invalid UTF-8
 * and non-string values are violations; null is valid. (2.4+)
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Length extends AbstractConstraint {

    public function __construct(
        public int $min = 0,
        public int $max = PHP_INT_MAX,
        string $message = '',
        array $groups = []
    ) {
        if ($min < 0 || $max < $min) {
            throw new InvalidSyntaxException('#[Length] needs 0 <= min <= max')
                ->withWinterErrorCode(ValidError::INVALID_CONSTRAINT_DECLARATION);
        }
        $this->customMessage = $message !== '';
        parent::__construct($message !== '' ? $message : self::boundsMessage(
            'length must be ',
            $min > 0,
            $max !== PHP_INT_MAX,
            'between {min} and {max}',
            'at least {min}',
            'at most {max}'
        ), $groups);
    }

    public function getMessageVariant(): string {
        return self::boundsVariant($this->min > 0, $this->max !== PHP_INT_MAX);
    }

    public function getMessageParameters(): array {
        return ['min' => $this->min, 'max' => $this->max];
    }

    public function isValid(mixed $value, ConstraintContext $ctx): bool {
        if ($value === null) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        // A string has at most as many characters as bytes.
        if (strlen($value) < $this->min || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        $len = mb_strlen($value, 'UTF-8');
        return $len >= $this->min && $len <= $this->max;
    }

    public function getCode(): string {
        return 'Length';
    }
}
