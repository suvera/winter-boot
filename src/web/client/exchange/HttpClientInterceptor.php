<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

/**
 * Auth, propagation, tracing or metrics around every call of a client group
 * (2.4+). Runs above RestTemplate::exchange(), so RestRequestCustomizers of
 * the group's template run after it. Must be stateless: one instance serves
 * every coroutine of a worker; per-request values come from the request.
 */
interface HttpClientInterceptor {
    public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse;
}
