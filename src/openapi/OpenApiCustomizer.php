<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

/**
 * Last-chance edit of a whole OpenAPI document (2.4+): servers per
 * environment, x- extensions. $document is "default", or "v<version>"
 * for a version document.
 */
interface OpenApiCustomizer {

    public function customize(array $document, string $documentName): array;
}
