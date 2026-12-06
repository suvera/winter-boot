<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\exception\code\RestError;

/**
 * HTTP 5xx response, mirroring Spring's HttpServerErrorException.
 */
class HttpServerErrorException extends HttpStatusCodeException {
    protected const DEFAULT_ERROR_CODE = RestError::HTTP_SERVER_ERROR;
}
