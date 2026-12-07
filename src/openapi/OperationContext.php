<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\stereotype\web\RequestMapping;
use ReflectionMethod;

/** Read-only facts about the operation an OperationCustomizer edits. */
final class OperationContext {

    public function __construct(
        private readonly RequestMapping $mapping,
        private readonly ReflectionMethod $method,
        private readonly string $httpMethod,
        private readonly string $pathTemplate,
        private readonly string $documentName,
    ) {
    }

    public function getMapping(): RequestMapping {
        return $this->mapping;
    }

    public function getMethod(): ReflectionMethod {
        return $this->method;
    }

    /** Upper case, e.g. GET. */
    public function getHttpMethod(): string {
        return $this->httpMethod;
    }

    /** The documented path, e.g. /orders/{id} (a path-versioned one carries its /vN). */
    public function getPathTemplate(): string {
        return $this->pathTemplate;
    }

    /** "default", or "v<version>" for a version document. */
    public function getDocumentName(): string {
        return $this->documentName;
    }
}
