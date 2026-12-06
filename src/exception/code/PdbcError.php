<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area PDBC: pdbc/ and ppa/. Numbers are never reused or renumbered. */
enum PdbcError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                = 'WINTER-PDBC-0000';
    case DATA_ACCESS                 = 'WINTER-PDBC-0001';
    case NON_TRANSIENT               = 'WINTER-PDBC-0002';
    case TRANSIENT                   = 'WINTER-PDBC-0003';
    case BAD_SQL_GRAMMAR             = 'WINTER-PDBC-0004';
    case CONCURRENCY_FAILURE         = 'WINTER-PDBC-0005';
    case DATA_INTEGRITY_VIOLATION    = 'WINTER-PDBC-0006';
    case CANNOT_GET_CONNECTION       = 'WINTER-PDBC-0007';
    case DATA_RETRIEVAL_FAILURE      = 'WINTER-PDBC-0008';
    case EMPTY_RESULT                = 'WINTER-PDBC-0009';
    case INCORRECT_RESULT_SIZE       = 'WINTER-PDBC-0010';
    case INVALID_RESULT_SET_ACCESS   = 'WINTER-PDBC-0011';
    case QUERY_TIMEOUT               = 'WINTER-PDBC-0012';
    case SQL_ERROR                   = 'WINTER-PDBC-0013';
    case FEATURE_NOT_SUPPORTED       = 'WINTER-PDBC-0014';
    case UNCATEGORIZED               = 'WINTER-PDBC-0015';
    case PPA_ERROR                   = 'WINTER-PDBC-0016';
    case INVALID_DATASOURCE_CONFIG   = 'WINTER-PDBC-0017';
    case MULTIPLE_PRIMARY            = 'WINTER-PDBC-0018';
    case DUPLICATE_NAME              = 'WINTER-PDBC-0019';
    case PRIMARY_NOT_FOUND           = 'WINTER-PDBC-0020';
    case DATASOURCE_NOT_FOUND        = 'WINTER-PDBC-0021';
    case OCI_CONNECT_FAILED          = 'WINTER-PDBC-0022';
    case QUEUE_RECORD_CLAIMED        = 'WINTER-PDBC-0023';
    case MT_DATASOURCE_NAME_MISSING  = 'WINTER-PDBC-0024';
    case MT_PROVIDER_CLASS_MISSING   = 'WINTER-PDBC-0025';
    case MT_PROVIDER_CLASS_NOT_FOUND = 'WINTER-PDBC-0026';
    case DRIVER_CLASS_NOT_FOUND      = 'WINTER-PDBC-0027';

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
            self::INVALID_DATASOURCE_CONFIG => 'Invalid syntax in the DataSource configuration',
            self::MULTIPLE_PRIMARY => 'Two DataSources cannot both be primary',
            self::DUPLICATE_NAME => 'Two DataSources cannot have the same name',
            self::PRIMARY_NOT_FOUND => 'No primary DataSource',
            self::DATASOURCE_NOT_FOUND => 'No DataSource with that name',
            self::OCI_CONNECT_FAILED => 'Could not connect to the Oracle database',
            self::QUEUE_RECORD_CLAIMED => 'A queue record was claimed',
            self::MT_DATASOURCE_NAME_MISSING => 'A multitenant-datasource is configured without name',
            self::MT_PROVIDER_CLASS_MISSING => 'A multitenant-datasource is configured without providerClass',
            self::MT_PROVIDER_CLASS_NOT_FOUND => 'The multitenant-datasource providerClass does not exist',
            self::DRIVER_CLASS_NOT_FOUND => 'The DataSource driverClass does not exist',
        };
    }
}
