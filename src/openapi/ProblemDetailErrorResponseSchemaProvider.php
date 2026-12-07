<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailsConfig;

/**
 * application/problem+json bodies (RFC 9457) of ProblemDetailErrorController:
 * the ProblemDetail members, the configured optional ones, and the
 * extension members of the framework problem types.
 */
final class ProblemDetailErrorResponseSchemaProvider implements ErrorResponseSchemaProvider {

    /** Extension members of framework problem types, by member. */
    public const EXTENSIONS = ['errors', 'truncated', 'supportedVersions'];

    public function __construct(private readonly ProblemDetailsConfig $config) {
    }

    public function errorResponse(int $status): array {
        return ['mediaType' => 'application/problem+json', 'schema' => ['$ref' => '#/components/schemas/ProblemDetail']];
    }

    public function components(): array {
        $members = [];
        foreach (ProblemDetail::RESERVED as $member) {
            $members[$member] = match ($member) {
                'type', 'instance' => ['type' => 'string', 'format' => 'uri-reference'],
                'status' => ['type' => 'integer', 'minimum' => 400, 'maximum' => 599],
                default => ['type' => 'string'],
            };
        }
        if ($this->config->includeTimestamp) {
            $members['timestamp'] = ['type' => 'string', 'format' => 'date-time'];
        }
        $members['errors'] = [
            'type' => 'array',
            'description' => 'validation-failed: the field failures',
            'items' => ['$ref' => '#/components/schemas/WinterFieldError'],
        ];
        $members['truncated'] = ['type' => 'boolean', 'description' => 'validation-failed: the list was cut'];
        $members['supportedVersions'] = [
            'type' => 'array',
            'description' => 'api-version-unsupported / api-version-not-acceptable: the versions to use',
            'items' => ['type' => 'string'],
        ];
        return [
            'ProblemDetail' => ['type' => 'object', 'properties' => $members, 'required' => ['status']],
            'WinterFieldError' => DefaultErrorResponseSchemaProvider::fieldError(),
        ];
    }
}
