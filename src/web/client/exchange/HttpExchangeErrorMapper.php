<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

/** Turns an error response (status >= 400) into a domain exception; null keeps the default. */
interface HttpExchangeErrorMapper {
    public function map(ClientResponse $response, ClientRequest $request): ?\Throwable;
}
