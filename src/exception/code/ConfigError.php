<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CONFIG: Properties, config files and YAML. Numbers are never reused or renumbered. */
enum ConfigError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED     = 'WINTER-CONFIG-0000';
    case PROPERTY_INVALID = 'WINTER-CONFIG-0001';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified configuration error',
            self::PROPERTY_INVALID => 'Invalid configuration property',
        };
    }
}
