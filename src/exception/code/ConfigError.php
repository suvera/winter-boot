<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CONFIG: Properties, config files and YAML. Numbers are never reused or renumbered. */
enum ConfigError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                = 'WINTER-CONFIG-0000';
    case PROPERTY_INVALID            = 'WINTER-CONFIG-0001';
    case INVALID_HOOK_FLAG           = 'WINTER-CONFIG-0002';
    case ADMIN_TOKEN_FILE_MISSING    = 'WINTER-CONFIG-0003';
    case ADMIN_TOKEN_FILE_UNREADABLE = 'WINTER-CONFIG-0004';
    case VALUE_PROPERTY_MISSING      = 'WINTER-CONFIG-0005';
    case VALUE_PROPERTY_INVALID      = 'WINTER-CONFIG-0006';
    case VALUE_PROPERTY_NULL         = 'WINTER-CONFIG-0007';
    case CONFIG_FILE_NOT_FOUND       = 'WINTER-CONFIG-0008';
    case CONFIG_FILE_EMPTY           = 'WINTER-CONFIG-0009';
    case CONFIG_FILE_UNREADABLE      = 'WINTER-CONFIG-0010';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified configuration error',
            self::PROPERTY_INVALID => 'Invalid configuration property',
            self::INVALID_HOOK_FLAG => 'Invalid server.swoole.hook_flags entry',
            self::ADMIN_TOKEN_FILE_MISSING => 'The winter.admin.auth.tokenFile does not exist',
            self::ADMIN_TOKEN_FILE_UNREADABLE => 'Could not read the winter.admin.auth.tokenFile',
            self::VALUE_PROPERTY_MISSING => 'A #[Value] config property is missing',
            self::VALUE_PROPERTY_INVALID => 'A #[Value] config property has an invalid value',
            self::VALUE_PROPERTY_NULL => 'A #[Value] config property is null for a non-nullable target',
            self::CONFIG_FILE_NOT_FOUND => 'The configuration file was not found',
            self::CONFIG_FILE_EMPTY => 'The module configuration is empty',
            self::CONFIG_FILE_UNREADABLE => 'Could not read the configuration file',
        };
    }
}
