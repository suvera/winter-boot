<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\exception\code\I18nError;
use dev\winterframework\exception\InvalidSyntaxException;
use dev\winterframework\util\log\Wlf4p;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Reads the message bundles once at startup (2.4+): `<basename>.yml` for
 * the default locale and `<basename>_<suffix>.yml` for each supported
 * locale and its fallbacks, from `<configDirectory>/<directory>` of each
 * config directory (later directories override keys of earlier ones). A
 * missing file is fine; a broken one stops startup.
 */
final class BundleLoader {
    use Wlf4p;

    public const MAX_FILE_BYTES = 1048576;
    public const MAX_KEY_LENGTH = 128;
    public const MAX_VALUE_LENGTH = 2048;
    private const KEY = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D';

    /**
     * @param string[] $configDirs
     * @return array<string, array<string, string>> locale tag => key => pattern
     */
    public static function load(I18nConfig $config, array $configDirs, ?ErrorCodeCatalog $catalog = null): array {
        $default = $config->getDefaultLocale();
        $files = [];
        foreach ($config->getSupportedLocales() as $supported) {
            foreach ($supported->fallbacks() as $l) {
                $files[$l->toTag()] ??= [$config->basename . '_' . $l->toFileSuffix() . '.yml'];
            }
        }
        // The default locale also reads <basename>.yml, first.
        array_unshift($files[$default->toTag()], $config->basename . '.yml');

        $bundles = [];
        $foundTags = [];
        foreach ($files as $tag => $names) {
            $bundle = [];
            $found = false;
            foreach ($configDirs as $dir) {
                foreach ($names as $name) {
                    $file = rtrim((string)$dir, '/') . '/' . $config->directory . '/' . $name;
                    if (!is_file($file)) {
                        continue;
                    }
                    $found = true;
                    foreach (self::readFile($file) as $key => $pattern) {
                        $bundle[$key] = $pattern;
                    }
                }
            }
            if ($catalog !== null) {
                $bundle = self::checkPlaceholders($bundle, $catalog, $tag);
            }
            if ($bundle !== []) {
                $bundles[$tag] = $bundle;
            }
            if ($found) {
                $foundTags[$tag] = true;
            }
        }
        foreach ($config->getSupportedLocales() as $supported) {
            $any = array_filter($supported->fallbacks(), fn(Locale $l) => isset($foundTags[$l->toTag()]));
            if ($any === [] && !$supported->equals($default)) {
                self::logInfo('i18n: no bundle file for supported locale ' . $supported->toTag()
                    . ' or its fallbacks; the default locale answers');
            }
        }
        return $bundles;
    }

    /** @return array<string, string> */
    public static function readFile(string $file): array {
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            throw self::invalid($file, 'is larger than 1 MiB');
        }
        try {
            $data = Yaml::parse((string)file_get_contents($file));
        } catch (Throwable $e) {
            throw self::invalid($file, 'is not valid YAML');
        }
        if ($data === null) {
            return [];
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw self::invalid($file, 'must be a map of keys to messages');
        }
        $out = [];
        self::flatten('', $data, $out, $file);
        return $out;
    }

    private static function flatten(string $prefix, array $data, array &$out, string $file): void {
        foreach ($data as $k => $v) {
            $key = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            if (is_array($v) && $v !== [] && !array_is_list($v)) {
                self::flatten($key, $v, $out, $file);
                continue;
            }
            if (strlen($key) > self::MAX_KEY_LENGTH || preg_match(self::KEY, $key) !== 1) {
                throw self::invalid($file, 'has an invalid key "' . mb_strcut((string)preg_replace('/[^\x20-\x7E]/', '?', $key), 0, 140) . '"');
            }
            if (!is_string($v) || mb_strlen($v, 'UTF-8') > self::MAX_VALUE_LENGTH || !mb_check_encoding($v, 'UTF-8')) {
                throw self::invalid($file, 'key "' . $key . '": the message must be a UTF-8 string of at most 2048 characters');
            }
            $out[$key] = $v;
        }
    }

    /**
     * A translation of an error code may only use placeholders its English
     * template has; one with others is dropped (WARNING), so the lookup
     * falls back.
     */
    private static function checkPlaceholders(array $bundle, ErrorCodeCatalog $catalog, string $tag): array {
        foreach ($bundle as $key => $pattern) {
            $code = $catalog->get($key);
            if ($code === null) {
                continue;
            }
            $extra = array_diff(self::placeholders($pattern), self::placeholders($code->template()));
            if ($extra !== []) {
                self::logWarning('i18n: ' . $tag . ' message ' . $key . ' uses placeholders its English template has not ({'
                    . implode('}, {', $extra) . '}); the translation is ignored');
                unset($bundle[$key]);
            }
        }
        return $bundle;
    }

    /** @return string[] */
    public static function placeholders(string $pattern): array {
        preg_match_all('/\{([A-Za-z][A-Za-z0-9_]*)\}/', $pattern, $m);
        return array_values(array_unique($m[1]));
    }

    private static function invalid(string $file, string $why): InvalidSyntaxException {
        return new InvalidSyntaxException('Message bundle ' . basename($file) . ' ' . $why)
            ->withWinterErrorCode(I18nError::BUNDLE_INVALID, ['file' => basename($file)]);
    }
}
