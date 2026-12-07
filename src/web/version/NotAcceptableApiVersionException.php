<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\FrameworkProblemSource;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/** 400: API version not available for this endpoint (2.4+). The request value is never echoed; the supported versions come from config. */
class NotAcceptableApiVersionException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = ApiVersionError::NOT_ACCEPTABLE;

    /** @param string[] $supported canonical supported versions */
    public function __construct(private readonly array $supported) {
        parent::__construct(HttpStatus::$BAD_REQUEST, 'API version not available for this endpoint');
    }

    public function getSlug(): string {
        return FrameworkProblem::API_VERSION_NOT_ACCEPTABLE;
    }

    public function getProblemDetail(): ?string {
        return 'API version not available for this endpoint';
    }

    public function getExtensions(): array {
        return ['supportedVersions' => $this->supported];
    }
}
