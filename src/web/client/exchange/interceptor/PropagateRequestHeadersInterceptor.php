<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange\interceptor;

use Closure;
use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;
use dev\winterframework\web\http\HttpRequest;

/**
 * Copies allow-listed headers of the current incoming request to the call
 * (propagate.headers), and its cookies when propagate.cookies is on (trusted
 * hosts only). Outside a request (CLI, scheduled or async work) nothing is
 * propagated. The caller's Authorization is never copied: use auth.type: relay.
 */
final class PropagateRequestHeadersInterceptor implements HttpClientInterceptor {
    use CredentialHostGuard;

    /**
     * @param Closure(): ?HttpRequest $currentRequest coroutine-scoped current request
     * @param string[] $headers
     * @param string[] $trustedHosts
     */
    public function __construct(
        private readonly Closure $currentRequest,
        private readonly array $headers,
        private readonly bool $cookies,
        private readonly array $trustedHosts
    ) {
    }

    public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
        $incoming = ($this->currentRequest)();
        if ($incoming !== null) {
            foreach ($this->headers as $name) {
                if ($request->getHeader($name) !== null) {
                    continue;
                }
                $values = $incoming->getHeader($name);
                if ($values !== null && $values !== []) {
                    $value = implode(', ', array_map('strval', $values));
                    if (strpbrk($value, "\r\n") === false) {
                        $request = $request->withHeader($name, $value);
                    }
                }
            }
            if ($this->cookies && $request->getHeader('Cookie') === null) {
                $cookie = $incoming->getCookieHeader();
                // Never to the base host by default: cookies go to trusted hosts only.
                if ($cookie !== '' && $this->allowed($request, '', $this->trustedHosts)) {
                    $request = $request->withHeader('Cookie', $cookie);
                }
            }
        }
        return $next->execute($request);
    }
}
