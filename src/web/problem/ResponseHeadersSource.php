<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

/**
 * An exception that carries response headers (Allow, Retry-After, ...).
 * The dispatcher sets them on the error response in both error formats,
 * before the error controller runs.
 */
interface ResponseHeadersSource {
    /** @return array<string, string> e.g. ['Allow' => 'GET, POST'] */
    public function getResponseHeaders(): array;
}
