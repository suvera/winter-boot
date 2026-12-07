<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

/**
 * Translated messages from the application's bundles (2.4+). Lookups never
 * throw and never do I/O: the bundles are loaded once at startup.
 */
interface MessageSource {

    /**
     * Looks $key up along $locale's fallback chain, then the default
     * locale; formats it with $args. Nothing found → $default, or $key
     * itself when $default is null.
     *
     * @param array<string, string|int|float|bool> $args
     */
    public function getMessage(string $key, array $args, Locale $locale, ?string $default = null): string;

    /**
     * Like getMessage(), but null when no bundle has $key, so the caller
     * keeps its own text.
     *
     * @param array<string, string|int|float|bool> $args
     * @return array{0: string, 1: Locale}|null the text and the locale whose bundle answered
     */
    public function translate(string $key, array $args, Locale $locale): ?array;
}
