<?php
declare(strict_types=1);

namespace dev\winterframework\ai;

use dev\winterframework\ai\exception\AiConfigurationException;
use dev\winterframework\core\context\PropertyContext;

/**
 * winter.ai.* (2.4+), validated at startup; immutable. Unknown keys, and
 * keys of later phases (clients, memory, runs, mcp, ...), stop the boot
 * instead of being ignored. The API key is never part of a message, and
 * actuator env/configprops mask it (its key name contains "apiKey").
 */
final class AiProperties {
    public const PREFIX = 'winter.ai.';

    public const PROVIDERS = [
        'anthropic' => 'https://api.anthropic.com',
        'openai' => 'https://api.openai.com/v1',
        'ollama' => 'http://localhost:11434/v1',
        'vllm' => '',
        'gemini-openai' => 'https://generativelanguage.googleapis.com/v1beta/openai',
    ];
    private const KEY_REQUIRED = ['anthropic', 'openai', 'gemini-openai'];
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    private const KEYS = [
        'enabled', 'provider', 'model', 'apiKey', 'baseUrl', 'apiVersion', 'maxTokens', 'effort',
        'connectTimeout', 'idleTimeout', 'maxRetries',
        'agent.maxIterations', 'agent.maxToolOutputBytes', 'agent.maxRunTokens',
    ];
    /** Designed keys not available yet: refused, so nobody believes they work. */
    private const DEFERRED = [
        'clients', 'memory', 'runs', 'budget', 'rateLimit', 'telemetry', 'mcp', 'promptCaching',
        'refusalFallback', 'callTimeout', 'proxy', 'strictTools', 'guardBaseUrls', 'restTemplate',
        'agent.maxParallelTools', 'agent.toolTimeout', 'agent.approvalTtl', 'agent.maxConcurrentRunsPerWorker',
    ];
    private const HEADER_NAME = '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/D';

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $provider = 'anthropic',
        public readonly string $model = '',
        public readonly string $apiKey = '',
        public readonly string $baseUrl = 'https://api.anthropic.com',
        public readonly string $apiVersion = '2026-10-21',
        public readonly int $maxTokens = 16000,
        public readonly string $effort = '',
        public readonly float $connectTimeout = 5.0,
        public readonly float $idleTimeout = 120.0,
        public readonly int $maxRetries = 2,
        public readonly array $headers = [],
        public readonly int $maxIterations = 10,
        public readonly int $maxToolOutputBytes = 32768,
        public readonly int $maxRunTokens = 200000,
        public readonly bool $enabled = true,
    ) {
    }

    /** True when the application has any winter.ai.* key. */
    public static function isPresent(PropertyContext $p): bool {
        foreach ($p->getAll() as $key => $_) {
            if ((string)$key === 'winter.ai' || str_starts_with((string)$key, self::PREFIX)) {
                return true;
            }
        }
        return false;
    }

    public static function fromProperties(PropertyContext $p): self {
        $v = [];
        $headers = [];
        foreach ($p->getAll() as $key => $_) {
            $key = (string)$key;
            if (!str_starts_with($key, self::PREFIX)) {
                continue;
            }
            $short = substr($key, strlen(self::PREFIX));
            $value = $p->get($key);
            if (str_starts_with($short, 'headers.')) {
                $headers[substr($short, 8)] = $value;
                continue;
            }
            self::flatten($short, $value, $v);
        }
        foreach (array_keys($v) as $key) {
            foreach (self::DEFERRED as $d) {
                if ($key === $d || str_starts_with($key, $d . '.')) {
                    throw new AiConfigurationException(self::PREFIX . $d . ' is not available in this version');
                }
            }
            if (!in_array($key, self::KEYS, true) && $key !== 'headers') {
                throw new AiConfigurationException(self::PREFIX . $key . ' is not a known key');
            }
        }
        if (isset($v['headers']) && $v['headers'] !== []) {
            throw new AiConfigurationException(self::PREFIX . 'headers must be a map of header names to values');
        }

        $enabled = $v['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new AiConfigurationException(self::PREFIX . 'enabled must be true or false');
        }
        if (!$enabled) {
            // Keys are still checked above; nothing else is required when off.
            return new self(enabled: false);
        }
        $provider = $v['provider'] ?? 'anthropic';
        if (!is_string($provider) || !array_key_exists($provider, self::PROVIDERS)) {
            throw new AiConfigurationException(self::PREFIX . 'provider must be one of ' . implode(', ', array_keys(self::PROVIDERS)));
        }
        $model = $v['model'] ?? '';
        if (!is_string($model) || trim($model) === '' || preg_match('/[\x00-\x1F\x7F]/', $model)) {
            throw new AiConfigurationException(self::PREFIX . 'model is required');
        }
        $apiKey = $v['apiKey'] ?? '';
        if (!is_string($apiKey) || preg_match('/[\x00-\x1F\x7F]/', $apiKey)) {
            throw new AiConfigurationException(self::PREFIX . 'apiKey must be a string without control characters');
        }
        if (self::isUnresolved($apiKey)) {
            // Never send a placeholder as the key.
            throw new AiConfigurationException(self::PREFIX . 'apiKey is an unresolved "$source.key" reference: register that property source');
        }
        if ($apiKey === '' && in_array($provider, self::KEY_REQUIRED, true)) {
            throw new AiConfigurationException(self::PREFIX . 'apiKey is required for provider ' . $provider);
        }
        $baseUrl = $v['baseUrl'] ?? '';
        if (!is_string($baseUrl)) {
            throw new AiConfigurationException(self::PREFIX . 'baseUrl must be a string');
        }
        $baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::PROVIDERS[$provider], '/');
        if ($baseUrl === '') {
            throw new AiConfigurationException(self::PREFIX . 'baseUrl is required for provider ' . $provider);
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new AiConfigurationException(self::PREFIX . 'baseUrl must be an http(s) URL without credentials, query or fragment');
        }
        $apiVersion = $v['apiVersion'] ?? '2026-10-21';
        if (!is_string($apiVersion) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $apiVersion) !== 1) {
            throw new AiConfigurationException(self::PREFIX . 'apiVersion must be a date like 2026-10-21');
        }
        $effort = $v['effort'] ?? '';
        if (!is_string($effort) || ($effort !== '' && !in_array($effort, self::EFFORTS, true))) {
            throw new AiConfigurationException(self::PREFIX . 'effort must be one of ' . implode(', ', self::EFFORTS));
        }
        if ($effort !== '' && $provider !== 'anthropic') {
            throw new AiConfigurationException(self::PREFIX . 'effort is supported for provider anthropic only');
        }
        $checkedHeaders = [];
        foreach ($headers as $name => $value) {
            $name = (string)$name;
            if (preg_match(self::HEADER_NAME, $name) !== 1) {
                throw new AiConfigurationException(self::PREFIX . 'headers: invalid header name');
            }
            if (!is_scalar($value) || preg_match('/[\r\n\x00]/', (string)$value) || self::isUnresolved((string)$value)) {
                throw new AiConfigurationException(self::PREFIX . 'headers.' . $name . ' must be a resolved single-line value');
            }
            $checkedHeaders[$name] = (string)$value;
        }

        return new self(
            provider: $provider,
            model: trim($model),
            apiKey: $apiKey,
            baseUrl: $baseUrl,
            apiVersion: $apiVersion,
            maxTokens: self::int($v, 'maxTokens', 16000, 1),
            effort: $effort,
            connectTimeout: self::seconds($v, 'connectTimeout', 5.0),
            idleTimeout: self::seconds($v, 'idleTimeout', 120.0),
            maxRetries: self::int($v, 'maxRetries', 2, 0),
            headers: $checkedHeaders,
            maxIterations: self::int($v, 'agent.maxIterations', 10, 1),
            maxToolOutputBytes: self::int($v, 'agent.maxToolOutputBytes', 32768, 256),
            maxRunTokens: self::int($v, 'agent.maxRunTokens', 200000, 0),
            enabled: $enabled,
        );
    }

    /** A "$source.key" placeholder left as is (its property source is not registered). */
    private static function isUnresolved(string $value): bool {
        return preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\./', $value) === 1;
    }

    private static function int(array $v, string $key, int $default, int $min): int {
        $raw = $v[$key] ?? $default;
        if (!is_int($raw) || $raw < $min) {
            throw new AiConfigurationException(self::PREFIX . $key . ' must be an integer >= ' . $min);
        }
        return $raw;
    }

    private static function seconds(array $v, string $key, float $default): float {
        $raw = $v[$key] ?? $default;
        if ((!is_int($raw) && !is_float($raw)) || $raw <= 0) {
            throw new AiConfigurationException(self::PREFIX . $key . ' must be a positive number of seconds');
        }
        return (float)$raw;
    }

    private static function flatten(string $key, mixed $value, array &$out): void {
        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            foreach ($value as $k => $child) {
                self::flatten($key . '.' . $k, $child, $out);
            }
            return;
        }
        $out[$key] = $value;
    }
}
