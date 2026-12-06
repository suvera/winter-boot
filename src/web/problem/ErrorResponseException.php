<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/**
 * Throw to answer with an exact problem. The ProblemDetail is
 * developer-authored, so its detail is sent even for 5xx. The exception
 * message is the problem's title (or the status reason phrase): that is
 * what logs and the legacy error body show. Headers are sent in both
 * error formats.
 */
class ErrorResponseException extends HttpRestException implements ErrorResponse {
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers extra response headers
     */
    public function __construct(
        private ProblemDetail $body,
        array $headers = [],
        ?\Throwable $previous = null
    ) {
        $this->headers = [];
        foreach ($headers as $name => $value) {
            $this->headers[(string)$name] = (string)$value;
        }
        $code = $body->getStatus();
        $title = $body->getTitle() ?? ProblemDetail::reasonPhrase($code) ?? (string)$code;
        parent::__construct(self::httpStatus($code), $title, $previous);
    }

    public function getStatusCode(): int {
        return $this->body->getStatus();
    }

    public function getBody(): ProblemDetail {
        return $this->body;
    }

    /** @return array<string, string> */
    public function getResponseHeaders(): array {
        return $this->headers;
    }

    /** The HttpStatus of a code, registering one for a code HttpStatus does not list. */
    public static function httpStatus(int $code): HttpStatus {
        if (!isset(HttpStatus::$OK)) {
            HttpStatus::init();
        }
        try {
            return HttpStatus::getStatus($code);
        } catch (\Throwable) {
            return new HttpStatus($code, (string)$code);
        }
    }
}
