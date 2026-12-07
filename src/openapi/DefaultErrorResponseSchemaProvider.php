<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

/**
 * The legacy error body of DefaultErrorController: {timestamp, status,
 * message, error}, plus the field list of a validation failure.
 */
final class DefaultErrorResponseSchemaProvider implements ErrorResponseSchemaProvider {

    public function errorResponse(int $status): array {
        return ['mediaType' => 'application/json', 'schema' => ['$ref' => '#/components/schemas/WinterError']];
    }

    public function components(): array {
        return [
            'WinterError' => [
                'type' => 'object',
                'properties' => [
                    'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                    'status' => ['type' => 'integer'],
                    'message' => ['type' => 'string', 'description' => 'The HTTP reason phrase'],
                    'error' => ['type' => ['string', 'null'], 'description' => 'Detail; null on 5xx'],
                    'errors' => [
                        'type' => 'array',
                        'description' => 'Validation failures (400)',
                        'items' => ['$ref' => '#/components/schemas/WinterFieldError'],
                    ],
                    'truncated' => ['type' => 'boolean', 'description' => 'The validation failure list was cut'],
                    'code' => ['type' => 'string', 'description' => 'The error code, e.g. WINTER-WEB-0001 (2.4+, unless winter.web.error.includeCode is false)'],
                    'incidentId' => ['type' => 'string', 'description' => 'On an unexpected 5xx: the id to quote to support; the log line carries it'],
                ],
                'required' => ['timestamp', 'status', 'message', 'error'],
            ],
            'WinterFieldError' => self::fieldError(),
        ];
    }

    /** One validation failure: never the rejected value. */
    public static function fieldError(): array {
        return [
            'type' => 'object',
            'properties' => [
                'field' => ['type' => 'string'],
                'in' => ['type' => 'string'],
                'code' => ['type' => 'string'],
                'message' => ['type' => 'string'],
            ],
            'required' => ['field', 'in', 'code', 'message'],
        ];
    }
}
