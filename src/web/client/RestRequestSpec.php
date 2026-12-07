<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\exception\code\RestError;

/**
 * One outgoing request as {@see RestRequestCustomizer}s see it: method
 * (upper case), final URL (query included) and flat headers. Immutable:
 * the with*() methods return a copy.
 */
final class RestRequestSpec {
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers
    ) {
    }

    /** Header value by case-insensitive name, null when absent. */
    public function getHeader(string $name): ?string {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    public function hasHeader(string $name): bool {
        return $this->getHeader($name) !== null;
    }

    /** Sets a header, replacing any value under the same name (any case). CR/LF is refused. */
    public function withHeader(string $name, string $value): self {
        self::assertNoCrlf($name, $value);
        $headers = $this->withoutHeader($name)->headers;
        $headers[$name] = $value;
        return new self($this->method, $this->url, $headers);
    }

    public function withoutHeader(string $name): self {
        $headers = [];
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) !== 0) {
                $headers[$k] = $v;
            }
        }
        return new self($this->method, $this->url, $headers);
    }

    /** A new path and query on the same scheme, host and port. */
    public function withUrl(string $url): self {
        self::assertSameDestination($this->url, $url);
        return new self($this->method, $url, $this->headers);
    }

    /**
     * Throws unless $changed keeps the scheme, host and port of $original and
     * adds no userinfo. Messages name scheme, host and port only.
     *
     * @throws RestClientException
     */
    public static function assertSameDestination(string $original, string $changed): void {
        $addsUserinfo = str_contains(self::authority($changed), '@') && !str_contains(self::authority($original), '@');
        if (!$addsUserinfo && self::destination($original) !== null
            && self::destination($original) === self::destination($changed)) {
            return;
        }
        throw (new RestClientException(
            'A request customizer may change path, query and headers only, not scheme, host or port: '
            . self::describe($original) . ' became ' . self::describe($changed)
        ))->withWinterErrorCode(RestError::DESTINATION_CHANGED);
    }

    /** @throws RestClientException */
    public static function assertNoCrlf(string $name, string $value): void {
        if (strpbrk($name, "\r\n") !== false || strpbrk($value, "\r\n") !== false) {
            throw new RestClientException('Invalid header: header names and values must not contain CR/LF');
        }
    }

    private static function destination(string $url): ?string {
        $p = parse_url($url);
        if ($p === false || !isset($p['host'], $p['scheme'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        $port = $p['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => 0,
        };
        return $scheme . '://' . strtolower($p['host']) . ':' . $port;
    }

    private static function authority(string $url): string {
        $rest = (string)preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url);
        return (string)strtok($rest, '/?#');
    }

    private static function describe(string $url): string {
        return self::destination($url) ?? 'an invalid url';
    }
}
