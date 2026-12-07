<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area HTTPCL: declarative HTTP clients (#[HttpExchange], doc 08). Boot,
 * response-mapping and test-kit errors; transport and status errors keep
 * their REST codes. Numbers are never reused or renumbered.
 */
enum HttpClError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED              = 'WINTER-HTTPCL-0000';
    case NOT_AN_INTERFACE          = 'WINTER-HTTPCL-0001';
    case EXCHANGE_ATTRIBUTE_MISSING = 'WINTER-HTTPCL-0002';
    case BEAN_NAME_CLASH           = 'WINTER-HTTPCL-0003';
    case URL_INVALID               = 'WINTER-HTTPCL-0004';
    case PATH_VARIABLE_MISMATCH    = 'WINTER-HTTPCL-0005';
    case BODY_DECLARATION_INVALID  = 'WINTER-HTTPCL-0006';
    case UNSUPPORTED_SIGNATURE     = 'WINTER-HTTPCL-0007';
    case RETRY_NOT_IDEMPOTENT      = 'WINTER-HTTPCL-0008';
    case UNSUPPORTED_ASPECT        = 'WINTER-HTTPCL-0009';
    case CREDENTIAL_HOST_REFUSED   = 'WINTER-HTTPCL-0010';
    case PROXY_FILE_INVALID        = 'WINTER-HTTPCL-0011';
    case GROUP_CONFIG_INVALID      = 'WINTER-HTTPCL-0012';
    case RESPONSE_MAPPING_FAILED   = 'WINTER-HTTPCL-0020';
    case CALL_CANCELLED            = 'WINTER-HTTPCL-0021';
    case STREAM_REEXECUTED         = 'WINTER-HTTPCL-0022';
    case DESTINATION_CHANGED       = 'WINTER-HTTPCL-0023';
    case REQUEST_BODY_NOT_ENCODABLE = 'WINTER-HTTPCL-0024';
    case MISSING_ARGUMENT          = 'WINTER-HTTPCL-0025';
    case TEST_UNEXPECTED_CALL      = 'WINTER-HTTPCL-0030';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified HTTP client error',
            self::NOT_AN_INTERFACE => '#[HttpExchange] must be on an interface',
            self::EXCHANGE_ATTRIBUTE_MISSING => 'HTTP client method without exactly one exchange attribute',
            self::BEAN_NAME_CLASH => 'HTTP client bean name or interface already provided',
            self::URL_INVALID => 'Invalid HTTP client base URL or path template',
            self::PATH_VARIABLE_MISMATCH => 'Path template placeholders and #[PathVariable] parameters do not match',
            self::BODY_DECLARATION_INVALID => 'Invalid HTTP client request body declaration',
            self::UNSUPPORTED_SIGNATURE => 'Unsupported HTTP client method signature',
            self::RETRY_NOT_IDEMPOTENT => '#[Retryable] on a non-idempotent HTTP client method',
            self::UNSUPPORTED_ASPECT => 'Unsupported aspect on an HTTP client method',
            self::CREDENTIAL_HOST_REFUSED => 'HTTP client credentials refused for the target host',
            self::PROXY_FILE_INVALID => 'HTTP client proxy file missing, different or unsafe',
            self::GROUP_CONFIG_INVALID => 'Invalid HTTP client group configuration',
            self::RESPONSE_MAPPING_FAILED => 'HTTP client response cannot be mapped to the return type',
            self::CALL_CANCELLED => 'HTTP client call cancelled before it was sent',
            self::STREAM_REEXECUTED => 'Streamed HTTP client call re-executed after items were delivered',
            self::DESTINATION_CHANGED => 'HTTP client interceptor changed the scheme, host or port',
            self::REQUEST_BODY_NOT_ENCODABLE => 'HTTP client request body cannot be encoded as JSON',
            self::MISSING_ARGUMENT => 'HTTP client required argument missing',
            self::TEST_UNEXPECTED_CALL => 'Recording transport received an unexpected call',
        };
    }
}
