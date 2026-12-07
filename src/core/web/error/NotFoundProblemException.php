<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\WebError;

/** No route for the request path (404). The legacy message is unchanged. */
class NotFoundProblemException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = WebError::NOT_FOUND;

    /**
     * @param string $method request method
     * @param string $path sanitized, percent-encoded request path
     * @param string $legacyMessage the message the legacy error body shows
     */
    public function __construct(
        private string $method,
        private string $path,
        string $legacyMessage
    ) {
        if (!isset(HttpStatus::$NOT_FOUND)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$NOT_FOUND, $legacyMessage);
        // 2.4+: normalized args for a translated message ({method}, {path}).
        $this->withWinterErrorCode(WebError::NOT_FOUND,
            ['method' => ErrorCodes::methodArg($method), 'path' => ErrorCodes::pathArg($path)]);
    }

    public function getSlug(): string {
        return FrameworkProblem::NOT_FOUND;
    }

    public function getProblemDetail(): ?string {
        return 'No endpoint for ' . FrameworkProblem::safeMethod($this->method) . ' ' . $this->path;
    }

    public function getExtensions(): array {
        return [];
    }
}
