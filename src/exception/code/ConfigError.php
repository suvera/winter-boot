<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area CONFIG: Properties, config files and YAML. Numbers are never reused or renumbered. */
enum ConfigError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-CONFIG-0000';

    public function template(): string {
        return 'Unclassified configuration error';
    }
}
