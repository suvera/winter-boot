<?php
declare(strict_types=1);

namespace dev\winterframework\openapi;

use dev\winterframework\core\app\WinterHeadlessWebApplication;
use dev\winterframework\exception\code\OpenApiError;
use dev\winterframework\exception\WinterException;
use Symfony\Component\Yaml\Yaml;

/**
 * Exports an application's OpenAPI document (2.4+) with a headless boot:
 * no server, no module begin() (except HeadlessSafeModule), no eager
 * beans, no connections. Works whether or not winter.openapi.enabled is
 * on. The document is the one the endpoint serves.
 */
final class OpenApiExporter {

    private function __construct() {
    }

    /**
     * @param class-string $appClass the #[WinterBootApplication] starter (its profile applies)
     * @param string $format json (pretty printed) or yaml
     * @param string|null $document a document name ("default", "v2"...); null for the first
     * @return array{name: string, body: string, document: array, names: string[]}
     */
    public static function export(string $appClass, string $format = 'json', ?string $document = null): array {
        if (!in_array($format, ['json', 'yaml'], true)) {
            throw self::failed('--format must be json or yaml');
        }
        $boot = new WinterHeadlessWebApplication();
        $boot->run($appClass);
        $web = $boot->getWebContext();
        $documents = OpenApiSupport::buildDocuments(
            $boot->getContextData(),
            $boot->getApplicationContext(),
            $web->getRequestMappingRegistry()
        );
        $names = array_keys($documents);
        $name = $document ?? $names[0];
        if (!isset($documents[$name])) {
            throw self::failed('unknown document; the application has: ' . implode(', ', $names));
        }
        $rendered = OpenApiController::render($documents[$name]);
        return [
            'name' => $name,
            'body' => $format === 'yaml' ? $rendered['yaml'] : $rendered['pretty'] . "\n",
            'document' => $documents[$name],
            'names' => $names,
        ];
    }

    /**
     * The first JSON pointer where two documents differ, or null when they
     * are equal (key order ignored, as JSON objects are unordered).
     */
    public static function firstDifference(mixed $expected, mixed $actual, string $pointer = ''): ?string {
        if (is_array($expected) && is_array($actual)) {
            $keys = array_unique(array_merge(array_keys($expected), array_keys($actual)));
            sort($keys, SORT_STRING);
            foreach ($keys as $k) {
                $at = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$k);
                if (!array_key_exists($k, $expected) || !array_key_exists($k, $actual)) {
                    return $at;
                }
                $d = self::firstDifference($expected[$k], $actual[$k], $at);
                if ($d !== null) {
                    return $d;
                }
            }
            return null;
        }
        return $expected === $actual ? null : ($pointer === '' ? '/' : $pointer);
    }

    /** Decodes a committed document (JSON, or YAML by its extension). */
    public static function readDocument(string $file): mixed {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw self::failed('cannot read the --check file');
        }
        try {
            return preg_match('/\.ya?ml$/i', $file) === 1
                ? json_decode(json_encode(Yaml::parse($raw), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)
                : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw self::failed('the --check file is not a valid document');
        }
    }

    public static function write(string $file, string $body): void {
        if (@file_put_contents($file, $body) === false) {
            throw self::failed('cannot write the output file');
        }
    }

    public static function failed(string $message): WinterException {
        return new WinterException('OpenAPI export: ' . $message)->withWinterErrorCode(OpenApiError::EXPORT_FAILED);
    }
}
