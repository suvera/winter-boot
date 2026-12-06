<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CORE: Application context, beans, boot and modules. Numbers are never reused or renumbered. */
enum CoreError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED        = 'WINTER-CORE-0000';
    case FOREIGN             = 'WINTER-CORE-0001';
    case INVALID_ERROR_CODES = 'WINTER-CORE-0002';
    case CATALOG_FROZEN      = 'WINTER-CORE-0003';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified core error',
            self::FOREIGN => 'Unexpected error',
            self::INVALID_ERROR_CODES => 'Invalid error code declaration',
            self::CATALOG_FROZEN => 'Error codes can only be registered during boot',
        };
    }
}
