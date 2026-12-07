<?php
declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\SemanticApiVersionParser;

/**
 * Puts an API version into outgoing {@see RestTemplate} calls (2.4+): as a
 * header, a query parameter or a "v"-prefixed path segment. A request
 * customizer like any other; immutable, so one inserter can serve
 * concurrent coroutines. With no version bound it changes nothing.
 */
final class ApiVersionInserter implements RestRequestCustomizer {
    public const HEADER = 'header';
    public const QUERY = 'query';
    public const PATH = 'path';

    private function __construct(
        private readonly string $insert,
        private readonly string $name,
        private readonly int $index,
        private readonly ?string $version = null
    ) {
    }

    public static function header(string $name): self {
        return new self(self::HEADER, self::assertName($name), 0);
    }

    public static function query(string $name): self {
        return new self(self::QUERY, self::assertName($name), 0);
    }

    /** The version becomes path segment $index of the URL path ("v2"). */
    public static function path(int $index): self {
        if ($index < 0 || $index > 32) {
            throw self::invalid('The API version path index must be from 0 to 32');
        }
        return new self(self::PATH, '', $index);
    }

    /**
     * `winter.rest.api-version.*` or a client group's `apiVersion.*`; null
     * when $insert is empty (off).
     *
     * @throws \dev\winterframework\exception\InvalidSyntaxException WINTER-APIVER-0005
     */
    public static function fromConfig(string $insert, string $name, mixed $index, string $where): ?self {
        $insert = strtolower(trim($insert));
        if ($insert === '') {
            return null;
        }
        try {
            return match ($insert) {
                self::HEADER => self::header($name !== '' ? $name : 'API-Version'),
                self::QUERY => self::query($name !== '' ? $name : 'version'),
                self::PATH => self::path(is_numeric($index) ? (int)$index : -1),
                default => throw ApiVersioning::invalid($where . '.insert must be header, query or path'
                    . ($insert === 'mediatype' ? ' (mediaType is not available in this release)' : '')),
            };
        } catch (RestClientException $e) {
            throw ApiVersioning::invalid($where . ': ' . $e->getMessage());
        }
    }

    /**
     * Configures a template from `winter.rest.api-version.*` (insert, name,
     * index, default) or a client group's `apiVersion.*` (keys relative to
     * $prefix). Unknown keys and bad values stop startup.
     *
     * @param array<string, mixed> $config keys without the prefix
     * @throws \dev\winterframework\exception\InvalidSyntaxException WINTER-APIVER-0005
     */
    public static function configure(RestTemplate $template, array $config, string $prefix): void {
        foreach (array_keys($config) as $key) {
            if (!in_array($key, ['insert', 'name', 'index', 'default'], true)) {
                throw ApiVersioning::invalid($prefix . '.' . $key . ' is not a known key');
            }
        }
        $inserter = self::fromConfig((string)($config['insert'] ?? ''), trim((string)($config['name'] ?? '')),
            $config['index'] ?? 0, $prefix);
        $default = $config['default'] ?? null;
        if (is_float($default)) {
            throw ApiVersioning::invalid($prefix . '.default must be quoted ("1.10"), a bare number loses digits');
        }
        $default = ($default === null || $default === '') ? null : (string)$default;
        if ($inserter === null) {
            if ($default !== null) {
                throw ApiVersioning::invalid($prefix . '.default needs ' . $prefix . '.insert');
            }
            return;
        }
        try {
            $template->setApiVersionInserter($inserter->withVersion($default));
        } catch (RestClientException) {
            throw ApiVersioning::invalid($prefix . '.default is not a version (1, 1.2 or 1.2.3)');
        }
    }

    /**
     * The same inserter bound to a version; null unbinds it.
     *
     * @throws RestClientException WINTER-APIVER-0007 for a value that is not a version
     */
    public function withVersion(?string $version): self {
        if ($version !== null) {
            $version = trim($version);
            if (SemanticApiVersionParser::tryParse($version) === null) {
                throw self::invalid('Invalid API version for a client call');
            }
        }
        return new self($this->insert, $this->name, $this->index, $version);
    }

    public function getVersion(): ?string {
        return $this->version;
    }

    public function getInsert(): string {
        return $this->insert;
    }

    /**
     * Adds the bound version, unless the request already carries one where
     * this inserter would put it (a method's own header, query parameter or
     * "vN" path segment wins over the template's version).
     */
    public function customize(RestRequestSpec $spec): RestRequestSpec {
        if ($this->version === null) {
            return $spec;
        }
        return match ($this->insert) {
            self::HEADER => $spec->hasHeader($this->name) ? $spec : $spec->withHeader($this->name, $this->version),
            self::QUERY => self::hasQueryParam($spec->url, $this->name) ? $spec
                : $spec->withUrl(self::withQueryParam($spec->url, $this->name, $this->version)),
            default => self::hasPathVersion($spec->url, $this->index) ? $spec
                : $spec->withUrl(self::withPathSegment($spec->url, $this->index,
                    (str_starts_with($this->version, 'v') || str_starts_with($this->version, 'V')) ? $this->version : 'v' . $this->version)),
        };
    }

    /** Pure: does the URL's query carry $name? */
    public static function hasQueryParam(string $url, string $name): bool {
        [, $query] = self::split($url);
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if (urldecode(explode('=', $pair, 2)[0]) === $name) {
                return true;
            }
        }
        return false;
    }

    /** Pure: is path segment $index of the URL a "vN" version? */
    public static function hasPathVersion(string $url, int $index): bool {
        [$base] = self::split($url);
        $path = preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://[^/]*(.*)$#', $base, $m) === 1 ? $m[1] : $base;
        $parts = explode('/', trim($path, '/'));
        return isset($parts[$index]) && preg_match(ApiVersioning::PATH_SEGMENT_REGEX, rawurldecode($parts[$index])) === 1;
    }

    /** Pure: sets one query parameter, replacing earlier values of it. */
    public static function withQueryParam(string $url, string $name, string $value): string {
        [$base, $query, $fragment] = self::split($url);
        $kept = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            if ($key !== $name) {
                $kept[] = $pair;
            }
        }
        $kept[] = rawurlencode($name) . '=' . rawurlencode($value);
        return $base . '?' . implode('&', $kept) . $fragment;
    }

    /** Pure: inserts $segment as path segment $index (at the end when the path is shorter). */
    public static function withPathSegment(string $url, int $index, string $segment): string {
        [$base, $query, $fragment] = self::split($url);
        $origin = '';
        $path = $base;
        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*://[^/]*)(.*)$#', $base, $m) === 1) {
            $origin = $m[1];
            $path = $m[2];
        }
        $parts = $path === '' || $path === '/' ? [] : explode('/', ltrim($path, '/'));
        array_splice($parts, min($index, count($parts)), 0, [rawurlencode($segment)]);
        return $origin . '/' . implode('/', $parts) . ($query !== '' ? '?' . $query : '') . $fragment;
    }

    /** @return array{0: string, 1: string, 2: string} before "?", the query, "#..." */
    private static function split(string $url): array {
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $q = strpos($url, '?');
        return $q === false ? [$url, '', $fragment] : [substr($url, 0, $q), substr($url, $q + 1), $fragment];
    }

    private static function assertName(string $name): string {
        if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/D', $name) !== 1) {
            throw self::invalid('The API version header or parameter name is not a valid token');
        }
        return $name;
    }

    private static function invalid(string $message): RestClientException {
        return (new RestClientException($message))->withWinterErrorCode(ApiVersionError::CLIENT_VERSION_INVALID);
    }
}
