<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\exception\code\RestError;

/**
 * HTTP 4xx response, mirroring Spring's HttpClientErrorException.
 */
class HttpClientErrorException extends HttpStatusCodeException {
    protected const DEFAULT_ERROR_CODE = RestError::HTTP_CLIENT_ERROR;
}
