<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area PDBC: pdbc/ and ppa/. Numbers are never reused or renumbered. */
enum PdbcError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED              = 'WINTER-PDBC-0000';
    case DATA_ACCESS               = 'WINTER-PDBC-0001';
    case NON_TRANSIENT             = 'WINTER-PDBC-0002';
    case TRANSIENT                 = 'WINTER-PDBC-0003';
    case BAD_SQL_GRAMMAR           = 'WINTER-PDBC-0004';
    case CONCURRENCY_FAILURE       = 'WINTER-PDBC-0005';
    case DATA_INTEGRITY_VIOLATION  = 'WINTER-PDBC-0006';
    case CANNOT_GET_CONNECTION     = 'WINTER-PDBC-0007';
    case DATA_RETRIEVAL_FAILURE    = 'WINTER-PDBC-0008';
    case EMPTY_RESULT              = 'WINTER-PDBC-0009';
    case INCORRECT_RESULT_SIZE     = 'WINTER-PDBC-0010';
    case INVALID_RESULT_SET_ACCESS = 'WINTER-PDBC-0011';
    case QUERY_TIMEOUT             = 'WINTER-PDBC-0012';
    case SQL_ERROR                 = 'WINTER-PDBC-0013';
    case FEATURE_NOT_SUPPORTED     = 'WINTER-PDBC-0014';
    case UNCATEGORIZED             = 'WINTER-PDBC-0015';
    case PPA_ERROR                 = 'WINTER-PDBC-0016';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified data access error',
            self::DATA_ACCESS => 'Data access failed',
            self::NON_TRANSIENT => 'Non-transient data access failure',
            self::TRANSIENT => 'Transient data access failure',
            self::BAD_SQL_GRAMMAR => 'Bad SQL grammar',
            self::CONCURRENCY_FAILURE => 'Concurrency failure',
            self::DATA_INTEGRITY_VIOLATION => 'Data integrity violation',
            self::CANNOT_GET_CONNECTION => 'Could not get a database connection',
            self::DATA_RETRIEVAL_FAILURE => 'Data retrieval failed',
            self::EMPTY_RESULT => 'Empty result',
            self::INCORRECT_RESULT_SIZE => 'Incorrect result size',
            self::INVALID_RESULT_SET_ACCESS => 'Invalid result set access',
            self::QUERY_TIMEOUT => 'Query timed out',
            self::SQL_ERROR => 'SQL error',
            self::FEATURE_NOT_SUPPORTED => 'Feature not supported by the driver',
            self::UNCATEGORIZED => 'Uncategorized data access failure',
            self::PPA_ERROR => 'Persistence mapping failed',
        };
    }
}
