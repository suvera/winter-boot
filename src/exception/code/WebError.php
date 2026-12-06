<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area WEB: Dispatcher, routing, binding, HTTP errors and problem details. Numbers are never reused or renumbered. */
enum WebError: string implements ErrorCode {
    case UNCLASSIFIED                   = 'WINTER-WEB-0000';
    case NOT_FOUND                      = 'WINTER-WEB-0001';
    case METHOD_NOT_ALLOWED             = 'WINTER-WEB-0002';
    case UNSUPPORTED_MEDIA_TYPE         = 'WINTER-WEB-0003';
    case PARAM_MISSING                  = 'WINTER-WEB-0010';
    case PARAM_INVALID                  = 'WINTER-WEB-0011';
    case BODY_INVALID_JSON              = 'WINTER-WEB-0012';
    case BODY_BINDING                   = 'WINTER-WEB-0013';
    case MISSING_PARAMETER              = 'WINTER-WEB-0014';
    case BAD_REQUEST                    = 'WINTER-WEB-0015';
    case INVALID_PROBLEM_DETAIL         = 'WINTER-WEB-0020';
    case INVALID_PROBLEM_DETAILS_CONFIG = 'WINTER-WEB-0021';
    case UNAUTHORIZED_DEFAULT           = 'WINTER-WEB-0401';
    case CORS_REJECTED                  = 'WINTER-WEB-0403';
    case INTERNAL                       = 'WINTER-WEB-0500';
    case RESPONSE_ENCODING              = 'WINTER-WEB-0502';
    case DUPLICATE_PATH                 = 'WINTER-WEB-0030';
    case CORS_WILDCARD_WITH_CREDENTIALS = 'WINTER-WEB-0031';
    case INVALID_HEADER_VALUE           = 'WINTER-WEB-0032';
    case SSE_LINE_BREAK                 = 'WINTER-WEB-0033';
    /** An interceptor path pattern that is not a valid regular expression (2.4+). */
    case INVALID_INTERCEPTOR_PATTERN = 'WINTER-WEB-0090';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Request failed',
            self::NOT_FOUND => 'No endpoint for {method} {path}',
            self::METHOD_NOT_ALLOWED => 'Method {method} is not supported here',
            self::UNSUPPORTED_MEDIA_TYPE => 'Expected one of {supported}',
            self::PARAM_MISSING => 'Required parameter "{name}" is missing',
            self::PARAM_INVALID => 'Parameter "{name}" has an invalid value',
            self::BODY_INVALID_JSON => 'The request body is not valid JSON',
            self::BODY_BINDING => 'The request body does not match the expected structure',
            self::MISSING_PARAMETER => 'Required parameter "{name}" is missing',
            self::BAD_REQUEST => 'Bad Request',
            self::INVALID_PROBLEM_DETAIL => 'Invalid problem detail',
            self::INVALID_PROBLEM_DETAILS_CONFIG => 'Invalid problem details configuration',
            self::UNAUTHORIZED_DEFAULT => 'Unauthorized',
            self::CORS_REJECTED => 'CORS request not allowed',
            self::INTERNAL => 'Internal Server Error',
            self::RESPONSE_ENCODING => 'Response body could not be encoded',
            self::DUPLICATE_PATH => 'Duplicate request mapping',
            self::CORS_WILDCARD_WITH_CREDENTIALS => 'CORS allowedOrigins "*" cannot be combined with allowCredentials',
            self::INVALID_HEADER_VALUE => 'Header values must not contain CR/LF characters',
            self::SSE_LINE_BREAK => 'SSE fields must not contain line breaks',
            self::INVALID_INTERCEPTOR_PATTERN => 'Interceptor path pattern is not a valid regular expression',
        };
    }

    public function title(): ?string {
        return match ($this) {
            self::NOT_FOUND => 'Resource not found',
            self::METHOD_NOT_ALLOWED => 'Method not allowed',
            self::UNSUPPORTED_MEDIA_TYPE => 'Unsupported media type',
            self::PARAM_MISSING => 'Bad request',
            self::PARAM_INVALID => 'Bad request',
            self::BODY_INVALID_JSON => 'Bad request',
            self::BODY_BINDING => 'Bad request',
            self::MISSING_PARAMETER => 'Bad request',
            self::BAD_REQUEST => 'Bad request',
            default => null,
        };
    }

    public function isClientVisible(): bool {
        return false;
    }
}
