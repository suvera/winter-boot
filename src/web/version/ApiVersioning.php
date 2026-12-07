<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\code\ApiVersionError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\web\http\HttpRequest;

/**
 * API versioning configuration, `winter.web.apiVersion.*` (2.4+). Built
 * once at boot in the master, immutable afterwards; null when no key is
 * set (versioning off). Unknown or unsupported keys stop startup.
 */
final class ApiVersioning {
    public const PREFIX = 'winter.web.apiVersion.';

    public const HEADER = 'header';
    public const QUERY = 'query';
    public const PATH = 'path';

    /** A path version segment: "v" plus 1-3 parts (the "v" is required, so "/7" is never a version). */
    public const PATH_SEGMENT_REGEX = '/^[vV][0-9]{1,6}(\.[0-9]{1,6}){0,2}$/D';

    private const KEYS = [
        'use.header', 'use.query', 'use.path', 'supportedVersions', 'detectSupportedVersions',
        'defaultVersion', 'vary', 'deprecations',
    ];

    /** @var array<string, ApiVersion> canonical => version, sorted */
    private array $supported;

    /**
     * @param array<string, ApiVersion> $supported
     * @param array<string, ApiVersionDeprecation> $deprecations canonical => entry
     */
    public function __construct(
        private string $strategy,
        private string $name,
        private int $index,
        array $supported,
        private ?ApiVersion $defaultVersion = null,
        private bool $vary = true,
        private array $deprecations = []
    ) {
        uasort($supported, fn(ApiVersion $a, ApiVersion $b) => $a->compareTo($b));
        $this->supported = $supported;
    }

    public static function isConfigured(PropertyContext $p): bool {
        foreach (array_keys($p->getAll()) as $key) {
            if (str_starts_with((string)$key, self::PREFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param ApiVersion[] $declared versions endpoints declare (fixed, or a baseline's base)
     * @throws InvalidSyntaxException WINTER-APIVER-0005 on any invalid key
     */
    public static function fromProperties(PropertyContext $p, array $declared = []): ?ApiVersioning {
        $values = [];
        foreach ($p->getAll() as $key => $value) {
            if (str_starts_with((string)$key, self::PREFIX)) {
                $values[substr((string)$key, strlen(self::PREFIX))] = $value;
            }
        }
        if ($values === []) {
            return null;
        }
        foreach (array_keys($values) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw self::invalid(self::PREFIX . $key . ' is not a known key'
                    . (str_starts_with($key, 'use.mediaType') || $key === 'parser' || $key === 'supportedVersionsHeader'
                        ? ' (not available in this release)' : ''));
            }
        }

        $use = array_values(array_filter(['header', 'query', 'path'], fn($k) => array_key_exists('use.' . $k, $values)));
        if (count($use) !== 1) {
            throw self::invalid(self::PREFIX . 'use needs exactly one of header, query or path');
        }
        $strategy = $use[0];
        $name = '';
        $index = 0;
        $raw = $values['use.' . $strategy];
        if ($strategy === self::PATH) {
            if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw)) || (int)$raw > 32) {
                throw self::invalid(self::PREFIX . 'use.path must be a segment index from 0 to 32');
            }
            $index = (int)$raw;
        } else {
            if (!is_string($raw) || preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/D', $raw) !== 1) {
                throw self::invalid(self::PREFIX . 'use.' . $strategy . ' must be a header or parameter name');
            }
            $name = $raw;
        }

        $supported = [];
        foreach (self::listOf($values, 'supportedVersions') as $v) {
            $parsed = self::version($v, 'supportedVersions');
            $supported[(string)$parsed] = $parsed;
        }
        if (self::bool($values, 'detectSupportedVersions', true)) {
            foreach ($declared as $v) {
                $supported[(string)$v] = $v;
            }
        }

        $default = null;
        if (isset($values['defaultVersion']) && $values['defaultVersion'] !== '') {
            $default = self::version($values['defaultVersion'], 'defaultVersion');
            if (!isset($supported[(string)$default])) {
                throw self::invalid(self::PREFIX . 'defaultVersion ' . $default . ' is not a supported version');
            }
        }

        $deprecations = [];
        foreach (self::listOf($values, 'deprecations') as $i => $entry) {
            $at = self::PREFIX . 'deprecations[' . $i . ']';
            if (!is_array($entry)) {
                throw self::invalid($at . ' must be a map');
            }
            foreach (array_keys($entry) as $k) {
                if (!in_array($k, ['version', 'deprecated', 'sunset', 'link'], true)) {
                    throw self::invalid($at . '.' . $k . ' is not a known key');
                }
            }
            $v = self::version($entry['version'] ?? null, 'deprecations[' . $i . '].version');
            $link = $entry['link'] ?? null;
            if ($link !== null && (!is_string($link) || preg_match('#^https?://[^\s\x00-\x1f\x7f<>"]{1,2000}$#D', $link) !== 1)) {
                throw self::invalid($at . '.link must be an http(s) URL');
            }
            $deprecations[(string)$v] = new ApiVersionDeprecation(
                self::date($entry['deprecated'] ?? null, $at . '.deprecated'),
                self::date($entry['sunset'] ?? null, $at . '.sunset'),
                $link
            );
        }

        return new ApiVersioning(
            $strategy,
            $name,
            $index,
            $supported,
            $default,
            self::bool($values, 'vary', true),
            $deprecations
        );
    }

    public function getStrategy(): string {
        return $this->strategy;
    }

    /** The header or query parameter name; '' for the path strategy. */
    public function getName(): string {
        return $this->name;
    }

    /** The path strategy's segment index, after the context path. */
    public function getIndex(): int {
        return $this->index;
    }

    public function isSupported(ApiVersion $v): bool {
        return isset($this->supported[(string)$v]);
    }

    /** @return ApiVersion[] sorted ascending */
    public function getSupportedVersions(): array {
        return array_values($this->supported);
    }

    /** @return string[] canonical, sorted ascending */
    public function getSupportedStrings(): array {
        return array_map('strval', array_keys($this->supported));
    }

    public function getDefaultVersion(): ?ApiVersion {
        return $this->defaultVersion;
    }

    public function getDeprecation(ApiVersion $v): ?ApiVersionDeprecation {
        return $this->deprecations[(string)$v] ?? null;
    }

    public function hasDeprecations(): bool {
        return $this->deprecations !== [];
    }

    /** The header Vary names for this strategy (header strategy with vary on), else null. */
    public function varyHeader(): ?string {
        return ($this->strategy === self::HEADER && $this->vary) ? $this->name : null;
    }

    /**
     * The raw version a header or query strategy reads; null when absent.
     * A query array counts as invalid (''). The path strategy reads the
     * segment in the dispatcher: null here.
     */
    public function rawVersion(HttpRequest $request): ?string {
        if ($this->strategy === self::HEADER) {
            $v = $request->getFirstHeader($this->name);
            return ($v === null || $v === '') ? null : (string)$v;
        }
        if ($this->strategy === self::QUERY) {
            $q = $request->getQueryParams();
            if (!array_key_exists($this->name, $q)) {
                return null;
            }
            return is_string($q[$this->name]) ? $q[$this->name] : '';
        }
        return null;
    }

    /**
     * Pure: the path strategy's split of a routed path ("v2/orders/7")
     * into [version segment, remaining path] when segment $index is
     * version-shaped, else null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function splitPathVersion(string $routedPath, int $index): ?array {
        $parts = explode('/', trim($routedPath, '/'));
        if (!isset($parts[$index]) || preg_match(self::PATH_SEGMENT_REGEX, $parts[$index]) !== 1) {
            return null;
        }
        $segment = $parts[$index];
        array_splice($parts, $index, 1);
        return [$segment, implode('/', $parts)];
    }

    /** Boot INFO summary; config values only. */
    public function describe(): string {
        $how = $this->strategy === self::PATH ? 'path segment ' . $this->index : $this->strategy . ' "' . $this->name . '"';
        return 'API versioning: ' . $how . ', supported [' . implode(', ', $this->getSupportedStrings()) . '], default '
            . ($this->defaultVersion !== null ? (string)$this->defaultVersion : 'none');
    }

    private static function listOf(array $values, string $key): array {
        $v = $values[$key] ?? [];
        if ($v === null || $v === '') {
            return [];
        }
        if (!is_array($v)) {
            throw self::invalid(self::PREFIX . $key . ' must be a list');
        }
        return array_values($v);
    }

    private static function bool(array $values, string $key, bool $default): bool {
        if (!array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }
        if (!is_bool($values[$key])) {
            throw self::invalid(self::PREFIX . $key . ' must be true or false');
        }
        return $values[$key];
    }

    private static function version(mixed $raw, string $key): ApiVersion {
        if (is_float($raw)) {
            // YAML reads an unquoted 1.10 as the number 1.1.
            throw self::invalid(self::PREFIX . $key . ' must be quoted ("1.10"), a bare number loses digits');
        }
        $v = (is_string($raw) || is_int($raw)) ? SemanticApiVersionParser::tryParse((string)$raw) : null;
        if ($v === null) {
            throw self::invalid(self::PREFIX . $key . ' is not a version (1, 1.2 or 1.2.3)');
        }
        return $v;
    }

    private static function date(mixed $raw, string $key): ?\DateTimeImmutable {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw)) {
            return (new \DateTimeImmutable('@' . $raw));
        }
        if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/D', $raw) === 1) {
            try {
                return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
            } catch (\Exception) {
                // falls through
            }
        }
        throw self::invalid($key . ' must be an ISO-8601 date');
    }

    public static function invalid(string $message): InvalidSyntaxException {
        return (new InvalidSyntaxException($message))->withWinterErrorCode(ApiVersionError::CONFIG_INVALID);
    }
}
