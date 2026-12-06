<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area ATTR: Attribute and stereotype validation at boot. Numbers are never reused or renumbered. */
enum AttrError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED      = 'WINTER-ATTR-0000';
    case INVALID_ATTRIBUTE = 'WINTER-ATTR-0001';
    case INVALID_SYNTAX    = 'WINTER-ATTR-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified attribute error',
            self::INVALID_ATTRIBUTE => 'Invalid attribute declaration',
            self::INVALID_SYNTAX => 'Invalid syntax',
        };
    }
}
