<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area PDBC: pdbc/ and ppa/. Numbers are never reused or renumbered. */
enum PdbcError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-PDBC-0000';

    public function template(): string {
        return 'Unclassified data access error';
    }
}
