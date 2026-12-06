<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area MIGR: SQL and OpenSearch migrations. Numbers are never reused or renumbered. */
enum MigrError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                = 'WINTER-MIGR-0000';
    case OPENSEARCH_MIGRATION_FAILED = 'WINTER-MIGR-0001';
    case SQL_MIGRATION_FAILED        = 'WINTER-MIGR-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified migration error',
            self::OPENSEARCH_MIGRATION_FAILED => 'OpenSearch migration failed',
            self::SQL_MIGRATION_FAILED => 'SQL migration failed',
        };
    }
}
