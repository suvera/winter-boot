<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange\interceptor;

use dev\winterframework\web\client\exchange\ClientExecution;
use dev\winterframework\web\client\exchange\ClientRequest;
use dev\winterframework\web\client\exchange\ClientResponse;
use dev\winterframework\web\client\exchange\HttpClientInterceptor;

/** Static auth (auth.type: bearer | basic | header): one header, only to the group base host or trusted hosts. */
final class StaticAuthInterceptor implements HttpClientInterceptor {
    use CredentialHostGuard;

    /** @param string[] $trustedHosts */
    public function __construct(
        private readonly string $headerName,
        #[\SensitiveParameter] private readonly string $headerValue,
        private readonly string $baseHost,
        private readonly array $trustedHosts
    ) {
    }

    public static function bearer(#[\SensitiveParameter] string $token, string $baseHost, array $trustedHosts): self {
        return new self('Authorization', 'Bearer ' . $token, $baseHost, $trustedHosts);
    }

    public static function basic(string $user, #[\SensitiveParameter] string $password, string $baseHost, array $trustedHosts): self {
        return new self('Authorization', 'Basic ' . base64_encode($user . ':' . $password), $baseHost, $trustedHosts);
    }

    public function intercept(ClientRequest $request, ClientExecution $next): ClientResponse {
        if ($request->getHeader($this->headerName) === null && $this->allowed($request, $this->baseHost, $this->trustedHosts)) {
            $request = $request->withHeader($this->headerName, $this->headerValue);
        }
        return $next->execute($request);
    }

    public function __debugInfo(): array {
        return ['header' => $this->headerName, 'baseHost' => $this->baseHost];
    }
}
