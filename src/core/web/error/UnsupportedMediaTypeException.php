<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;
use dev\winterframework\exception\code\WebError;

/**
 * The request Content-Type is not one the route consumes: 400 by default,
 * 415 with `winter.web.strictStatusCodes` (then POST also gets Accept-Post).
 */
class UnsupportedMediaTypeException extends HttpRestException implements FrameworkProblemSource, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = WebError::UNSUPPORTED_MEDIA_TYPE;

    /** @var string[] */
    private array $supported;

    /**
     * @param HttpStatus $status 400, or 415 when strict
     * @param string[] $supported media types the route consumes
     * @param bool $acceptPost send Accept-Post (a 415 for a POST)
     * @param string $legacyMessage the message the legacy error body shows
     */
    public function __construct(
        HttpStatus $status,
        array $supported,
        private bool $acceptPost,
        string $legacyMessage
    ) {
        $this->supported = array_values(array_map('strval', $supported));
        parent::__construct($status, $legacyMessage);
    }

    /** @return string[] */
    public function getSupported(): array {
        return $this->supported;
    }

    public function getSlug(): string {
        return FrameworkProblem::UNSUPPORTED_MEDIA_TYPE;
    }

    public function getProblemDetail(): ?string {
        return 'Expected one of ' . implode(', ', $this->supported);
    }

    public function getExtensions(): array {
        return ['supported' => $this->supported];
    }

    public function getResponseHeaders(): array {
        if ($this->acceptPost && $this->getStatus()->getValue() === 415) {
            return ['Accept-Post' => implode(', ', $this->supported)];
        }
        return [];
    }
}
