<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\FrameworkProblemSource;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/** 400: API version is required (2.4+). The request value is never echoed. */
class MissingApiVersionException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = ApiVersionError::MISSING;

    public function __construct() {
        parent::__construct(HttpStatus::$BAD_REQUEST, 'API version is required');
    }

    public function getSlug(): string {
        return FrameworkProblem::API_VERSION_MISSING;
    }

    public function getProblemDetail(): ?string {
        return 'API version is required';
    }

    public function getExtensions(): array {
        return [];
    }
}
