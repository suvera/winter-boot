<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

/**
 * Anything that knows its own problem representation. Extra response
 * headers (e.g. Retry-After) come from getResponseHeaders().
 */
interface ErrorResponse extends ResponseHeadersSource {
    public function getStatusCode(): int;

    public function getBody(): ProblemDetail;
}
