<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area VALID: Validation (#[Valid], constraints, #[Validated]). Numbers are never reused or renumbered. */
enum ValidError: string implements ErrorCode {
    case UNCLASSIFIED                   = 'WINTER-VALID-0000';
    case VALIDATION_FAILED              = 'WINTER-VALID-0001';
    case METHOD_ARGUMENTS_INVALID       = 'WINTER-VALID-0002';
    case INVALID_PATTERN                = 'WINTER-VALID-0003';
    case INVALID_CONSTRAINT_CODE        = 'WINTER-VALID-0004';
    case INVALID_CONSTRAINT_DECLARATION = 'WINTER-VALID-0005';
    case NO_CONTEXT                     = 'WINTER-VALID-0006';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified validation error',
            self::VALIDATION_FAILED => '{count} field(s) are invalid',
            self::METHOD_ARGUMENTS_INVALID => 'Invalid method arguments',
            self::INVALID_PATTERN => 'Invalid #[Pattern] regex',
            self::INVALID_CONSTRAINT_CODE => 'Invalid constraint code',
            self::INVALID_CONSTRAINT_DECLARATION => 'Invalid constraint declaration',
            self::NO_CONTEXT => 'No application context is available to this validation',
        };
    }

    public function title(): ?string {
        return match ($this) {
            self::VALIDATION_FAILED => 'Validation failed',
            default => null,
        };
    }

    public function isClientVisible(): bool {
        return false;
    }
}
