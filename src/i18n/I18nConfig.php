<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\code\I18nError;
use dev\winterframework\exception\InvalidSyntaxException;

/**
 * winter.i18n.* (2.4+), validated at startup. Immutable.
 */
final class I18nConfig {
    public const PREFIX = 'winter.i18n.';
    private const KEYS = [
        'enabled', 'defaultLocale', 'supportedLocales', 'directory', 'basename', 'resolvers',
        'acceptLanguage.maxLength', 'acceptLanguage.maxEntries',
    ];
    private const NAME = '/^[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*$/D';

    /** @param Locale[] $supportedLocales always contains $defaultLocale */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly ?Locale $defaultLocale = null,
        public readonly array $supportedLocales = [],
        public readonly string $directory = 'i18n',
        public readonly string $basename = 'messages',
        /** @var string[] ordered resolver names: "header" */
        public readonly array $resolvers = ['header'],
        public readonly int $acceptLanguageMaxLength = 256,
        public readonly int $acceptLanguageMaxEntries = 10,
    ) {
    }

    public function getDefaultLocale(): Locale {
        return $this->defaultLocale ?? Locale::parse('en');
    }

    /** @return Locale[] */
    public function getSupportedLocales(): array {
        return $this->supportedLocales !== [] ? $this->supportedLocales : [$this->getDefaultLocale()];
    }

    public static function fromProperties(PropertyContext $p): self {
        $v = [];
        foreach ($p->getAll() as $key => $value) {
            if (str_starts_with((string)$key, self::PREFIX)) {
                self::flatten(substr((string)$key, strlen(self::PREFIX)), $value, $v);
            }
        }
        foreach (array_keys($v) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw self::invalid(self::PREFIX . $key . ' is not a known key');
            }
        }
        $enabled = $v['enabled'] ?? false;
        if (!is_bool($enabled)) {
            throw self::invalid(self::PREFIX . 'enabled must be true or false');
        }
        $default = self::locale($v['defaultLocale'] ?? 'en');
        $supported = [$default->toTag() => $default];
        $list = $v['supportedLocales'] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw self::invalid(self::PREFIX . 'supportedLocales must be a list');
        }
        foreach ($list as $tag) {
            $l = self::locale($tag);
            $supported[$l->toTag()] ??= $l;
        }
        $directory = $v['directory'] ?? 'i18n';
        $basename = $v['basename'] ?? 'messages';
        foreach (['directory' => $directory, 'basename' => $basename] as $k => $name) {
            if (!is_string($name) || preg_match(self::NAME, $name) !== 1) {
                throw self::invalid(self::PREFIX . $k . ' must be a relative name of letters, digits, "_" and "-"');
            }
        }
        $resolvers = $v['resolvers'] ?? ['header'];
        if (!is_array($resolvers) || !array_is_list($resolvers)) {
            throw self::invalid(self::PREFIX . 'resolvers must be a list');
        }
        foreach ($resolvers as $r) {
            if ($r !== 'header') {
                throw self::invalid(self::PREFIX . 'resolvers: only "header" is supported (or a "localeResolver" bean)');
            }
        }
        return new self(
            $enabled, $default, array_values($supported), $directory, $basename, array_values(array_unique($resolvers)),
            self::int($v, 'acceptLanguage.maxLength', 256), self::int($v, 'acceptLanguage.maxEntries', 10),
        );
    }

    private static function locale(mixed $tag): Locale {
        $l = is_string($tag) ? Locale::parse($tag) : null;
        if ($l === null) {
            $shown = is_string($tag) ? (string)preg_replace('/[^A-Za-z0-9_-]/', '?', mb_strcut($tag, 0, 35)) : get_debug_type($tag);
            throw new InvalidSyntaxException('Invalid locale "' . $shown . '" in ' . self::PREFIX . '*')
                ->withWinterErrorCode(I18nError::BAD_LOCALE_CONFIG, ['locale' => $shown]);
        }
        return $l;
    }

    private static function int(array $v, string $key, int $default): int {
        $raw = $v[$key] ?? $default;
        if (!is_int($raw) || $raw < 1) {
            throw self::invalid(self::PREFIX . $key . ' must be a positive integer');
        }
        return $raw;
    }

    public static function invalid(string $message): InvalidSyntaxException {
        return new InvalidSyntaxException($message)->withWinterErrorCode(I18nError::CONFIG_INVALID);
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
