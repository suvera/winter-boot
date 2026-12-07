<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\core\context\PropertyContext;

/**
 * winter.openapi.* (2.4+), validated once at boot; immutable. Error
 * messages name the key, never a value.
 */
final class OpenApiConfig {

    public const PREFIX = 'winter.openapi.';

    private const KEYS = [
        'enabled', 'path', 'yaml', 'title', 'version', 'description', 'servers', 'includeInternal',
        'excludePaths', 'operationIdStyle', 'defaultErrorResponses', 'versionDocuments',
    ];

    /** Keys of the design that are not part of this release. */
    private const NOT_AVAILABLE = ['groups', 'errorCodes', 'ui'];

    public const STYLES = ['camel', 'snake', 'method'];

    /**
     * @param array<int, array{url: string, description?: string}> $servers
     * @param string[] $excludePaths compiled regexes (with delimiters)
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $path = '/openapi',
        public readonly bool $yaml = true,
        public readonly string $title = '',
        public readonly string $version = '',
        public readonly string $description = '',
        public readonly array $servers = [],
        public readonly bool $includeInternal = false,
        public readonly array $excludePaths = [],
        public readonly string $operationIdStyle = 'camel',
        public readonly bool $defaultErrorResponses = true,
        public readonly bool $versionDocuments = true,
    ) {
    }

    /** @throws InvalidSyntaxException WINTER-OPENAPI-0002 on any invalid key */
    public static function fromProperties(PropertyContext $p): self {
        $values = [];
        foreach ($p->getAll() as $key => $value) {
            if (str_starts_with((string)$key, self::PREFIX)) {
                $values[substr((string)$key, strlen(self::PREFIX))] = $value;
            }
        }
        foreach (array_keys($values) as $key) {
            $key = (string)$key;
            if (!in_array($key, self::KEYS, true)) {
                $head = explode('.', $key)[0];
                throw self::invalid(self::PREFIX . $key . ' is not a known key'
                    . (in_array($head, self::NOT_AVAILABLE, true) ? ' (not available in this release)' : ''));
            }
        }

        $path = self::string($values, 'path', '/openapi');
        $path = '/' . trim($path, '/');
        if ($path === '/' || preg_match('#^/[A-Za-z0-9_\-.]+(/[A-Za-z0-9_\-.]+)*$#D', $path) !== 1
            || str_contains($path, '..')) {
            throw self::invalid(self::PREFIX . 'path must be a non-empty path of letters, digits, "_", "-", "." and "/"');
        }

        $servers = [];
        foreach (self::listOf($values, 'servers') as $i => $server) {
            $at = self::PREFIX . 'servers[' . $i . ']';
            if (is_string($server)) {
                $server = ['url' => $server];
            }
            if (!is_array($server) || !isset($server['url']) || !is_string($server['url']) || $server['url'] === '') {
                throw self::invalid($at . '.url must be a non-empty string');
            }
            foreach (array_keys($server) as $k) {
                if (!in_array($k, ['url', 'description'], true)) {
                    throw self::invalid($at . '.' . $k . ' is not a known key');
                }
            }
            if (isset($server['description']) && !is_string($server['description'])) {
                throw self::invalid($at . '.description must be a string');
            }
            $servers[] = array_filter(
                ['url' => $server['url'], 'description' => $server['description'] ?? null],
                fn($v) => $v !== null && $v !== ''
            );
        }

        $exclude = [];
        foreach (self::listOf($values, 'excludePaths') as $i => $regex) {
            $at = self::PREFIX . 'excludePaths[' . $i . ']';
            if (!is_string($regex) || $regex === '') {
                throw self::invalid($at . ' must be a non-empty regex string');
            }
            $compiled = '#' . str_replace('#', '\#', $regex) . '#';
            if (@preg_match($compiled, '') === false) {
                throw self::invalid($at . ' is not a valid regex');
            }
            $exclude[] = $compiled;
        }

        $style = self::string($values, 'operationIdStyle', 'camel');
        if (!in_array($style, self::STYLES, true)) {
            throw self::invalid(self::PREFIX . 'operationIdStyle must be one of ' . implode(', ', self::STYLES));
        }

        return new self(
            self::bool($values, 'enabled', false),
            $path,
            self::bool($values, 'yaml', true),
            self::string($values, 'title', ''),
            self::string($values, 'version', ''),
            self::string($values, 'description', ''),
            $servers,
            self::bool($values, 'includeInternal', false),
            $exclude,
            $style,
            self::bool($values, 'defaultErrorResponses', true),
            self::bool($values, 'versionDocuments', true),
        );
    }

    public function isExcluded(string $template): bool {
        foreach ($this->excludePaths as $regex) {
            if (preg_match($regex, $template) === 1) {
                return true;
            }
        }
        return false;
    }

    public static function invalid(string $message): InvalidSyntaxException {
        return new InvalidSyntaxException($message)->withWinterErrorCode(OpenApiError::CONFIG_INVALID);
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

    private static function string(array $values, string $key, string $default): string {
        if (!array_key_exists($key, $values) || $values[$key] === null) {
            return $default;
        }
        if (!is_string($values[$key]) && !is_int($values[$key])) {
            throw self::invalid(self::PREFIX . $key . ' must be a string');
        }
        return (string)$values[$key];
    }
}
