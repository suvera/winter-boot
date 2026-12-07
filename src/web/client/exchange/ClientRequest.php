<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestRequestSpec;

/**
 * One outgoing #[HttpExchange] call, built per invocation (2.4+).
 * Immutable: interceptors return changed copies. The URL is fully expanded,
 * query included; withUrl() may change path and query only.
 */
final class ClientRequest {
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly ExchangeMethod $target,
    ) {
    }

    public function getHeader(string $name): ?string {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    /** Sets a header (replacing any value under the same name, any case); CR/LF is refused. */
    public function withHeader(string $name, string $value): self {
        RestRequestSpec::assertNoCrlf($name, $value);
        $headers = $this->withoutHeader($name)->headers;
        $headers[$name] = $value;
        return new self($this->method, $this->url, $headers, $this->body, $this->target);
    }

    public function withoutHeader(string $name): self {
        $headers = [];
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) !== 0) {
                $headers[$k] = $v;
            }
        }
        return new self($this->method, $this->url, $headers, $this->body, $this->target);
    }

    /** A new path and query; a changed scheme, host or port throws. */
    public function withUrl(string $url): self {
        try {
            RestRequestSpec::assertSameDestination($this->url, $url);
        } catch (RestClientException $e) {
            throw new RestClientException('An HTTP client interceptor may change path, query and headers only,'
                . ' not scheme, host or port (' . $this->target->shortKey() . ')', 0, $e)
                ->withWinterErrorCode(HttpClError::DESTINATION_CHANGED);
        }
        return new self($this->method, $url, $this->headers, $this->body, $this->target);
    }

    /** Lower-case host of the URL. */
    public function host(): string {
        return strtolower((string)parse_url($this->url, PHP_URL_HOST));
    }
}
