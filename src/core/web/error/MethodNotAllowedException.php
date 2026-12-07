<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ResponseHeadersSource;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\WebError;

/** The path exists for other methods (405, `winter.web.strictStatusCodes`). Carries the Allow header. */
class MethodNotAllowedException extends HttpRestException implements FrameworkProblemSource, ResponseHeadersSource {
    protected const DEFAULT_ERROR_CODE = WebError::METHOD_NOT_ALLOWED;

    /** @var string[] */
    private array $allowed;

    /**
     * @param string $method request method
     * @param string[] $allowed methods mapped for the path
     */
    public function __construct(private string $method, array $allowed) {
        if (!isset(HttpStatus::$METHOD_NOT_ALLOWED)) {
            HttpStatus::init();
        }
        $allowed = array_values(array_unique(array_map('strtoupper', $allowed)));
        sort($allowed);
        $this->allowed = $allowed;
        parent::__construct(
            HttpStatus::$METHOD_NOT_ALLOWED,
            'Method ' . FrameworkProblem::safeMethod($method) . ' is not supported here'
        );
        $this->withWinterErrorCode(WebError::METHOD_NOT_ALLOWED, ['method' => ErrorCodes::methodArg($method)]);
    }

    /** @return string[] */
    public function getAllowedMethods(): array {
        return $this->allowed;
    }

    public function getSlug(): string {
        return FrameworkProblem::METHOD_NOT_ALLOWED;
    }

    public function getProblemDetail(): ?string {
        return $this->getMessage();
    }

    public function getExtensions(): array {
        return ['allowed' => $this->allowed];
    }

    public function getResponseHeaders(): array {
        return ['Allow' => implode(', ', $this->allowed)];
    }
}
