<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

/**
 * The error body of documented error responses (2.4+). At most one bean;
 * without one the framework describes its own error controller.
 */
interface ErrorResponseSchemaProvider {

    /**
     * @return array{mediaType: string, schema: array} the schema may be a "$ref"
     *         into components() names
     */
    public function errorResponse(int $status): array;

    /** @return array<string, array> component schemas the responses refer to */
    public function components(): array;
}
