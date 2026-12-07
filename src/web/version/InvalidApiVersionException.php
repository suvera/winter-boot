<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\FrameworkProblemSource;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/** 400: Invalid API version (2.4+). The request value is never echoed. */
class InvalidApiVersionException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = ApiVersionError::INVALID;

    public function __construct() {
        parent::__construct(HttpStatus::$BAD_REQUEST, 'Invalid API version');
    }

    public function getSlug(): string {
        return FrameworkProblem::API_VERSION_INVALID;
    }

    public function getProblemDetail(): ?string {
        return 'Invalid API version';
    }

    public function getExtensions(): array {
        return [];
    }
}
