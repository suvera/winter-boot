<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\FrameworkProblemSource;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/** 400: Unsupported API version (2.4+). The request value is never echoed; the supported versions come from config. */
class UnsupportedApiVersionException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = ApiVersionError::UNSUPPORTED;

    /** @param string[] $supported canonical supported versions */
    public function __construct(private readonly array $supported) {
        parent::__construct(HttpStatus::$BAD_REQUEST, 'Unsupported API version');
    }

    public function getSlug(): string {
        return FrameworkProblem::API_VERSION_UNSUPPORTED;
    }

    public function getProblemDetail(): ?string {
        return 'Unsupported API version';
    }

    public function getExtensions(): array {
        return ['supportedVersions' => $this->supported];
    }
}
