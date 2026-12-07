<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

/** Slugs and titles of the framework problem types (`{typeBaseUri}{slug}`). */
final class FrameworkProblem {
    public const NOT_FOUND = 'not-found';
    public const METHOD_NOT_ALLOWED = 'method-not-allowed';
    public const UNSUPPORTED_MEDIA_TYPE = 'unsupported-media-type';
    public const BAD_REQUEST = 'bad-request';
    public const VALIDATION_FAILED = 'validation-failed';
    public const API_VERSION_INVALID = 'api-version-invalid';
    public const API_VERSION_MISSING = 'api-version-missing';
    public const API_VERSION_UNSUPPORTED = 'api-version-unsupported';
    public const API_VERSION_NOT_ACCEPTABLE = 'api-version-not-acceptable';

    public const TITLES = [
        self::NOT_FOUND => 'Resource not found',
        self::METHOD_NOT_ALLOWED => 'Method not allowed',
        self::UNSUPPORTED_MEDIA_TYPE => 'Unsupported media type',
        self::BAD_REQUEST => 'Bad request',
        self::VALIDATION_FAILED => 'Validation failed',
        self::API_VERSION_INVALID => 'Invalid API version',
        self::API_VERSION_MISSING => 'API version required',
        self::API_VERSION_UNSUPPORTED => 'Unsupported API version',
        self::API_VERSION_NOT_ACCEPTABLE => 'API version not available',
    ];

    private function __construct() {
    }

    public static function title(string $slug): ?string {
        return self::TITLES[$slug] ?? null;
    }

    /**
     * An HTTP method token safe to repeat in a message: 1-20 letters,
     * uppercased, else "UNKNOWN". The method comes from the request line.
     */
    public static function safeMethod(string $method): string {
        return preg_match('/^[A-Za-z]{1,20}$/D', $method) ? strtoupper($method) : 'UNKNOWN';
    }
}
