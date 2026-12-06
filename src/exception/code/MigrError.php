<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area MIGR: SQL and OpenSearch migrations. Numbers are never reused or renumbered. */
enum MigrError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-MIGR-0000';

    public function template(): string {
        return 'Unclassified migration error';
    }
}
