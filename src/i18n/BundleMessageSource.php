<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use Closure;

/**
 * The MessageSource of winter.i18n (2.4+): one immutable map of bundles,
 * loaded once at startup before the server forks. With i18n off it has no
 * bundles and every lookup answers the default.
 *
 * Formatting is one strtr() pass of {name} → value: an argument that
 * itself contains "{x}" is never expanded; unknown placeholders stay as
 * they are; numbers are formatted independently of the locale.
 */
final class BundleMessageSource implements MessageSource {

    /** @var array<string, array<string, string>>|null */
    private ?array $bundles = null;

    /** @param Closure(): array<string, array<string, string>> $loader */
    public function __construct(private readonly I18nConfig $config, private readonly ?Closure $loader = null) {
    }

    /** Loads the bundles now (startup), so a broken file stops the boot. */
    public function load(): void {
        $this->bundles ??= $this->loader !== null ? ($this->loader)() : [];
    }

    public function getMessage(string $key, array $args, Locale $locale, ?string $default = null): string {
        return $this->translate($key, $args, $locale)[0] ?? ($default !== null ? self::format($default, $args) : $key);
    }

    public function translate(string $key, array $args, Locale $locale): ?array {
        $this->load();
        if ($this->bundles === []) {
            return null;
        }
        $chain = $locale->fallbacks();
        foreach ($this->config->getDefaultLocale()->fallbacks() as $d) {
            $chain[] = $d;
        }
        foreach ($chain as $candidate) {
            $pattern = $this->bundles[$candidate->toTag()][$key] ?? null;
            if ($pattern !== null) {
                return [self::format($pattern, $args), $candidate];
            }
        }
        return null;
    }

    /** @param array<string, mixed> $args */
    public static function format(string $pattern, array $args): string {
        if ($args === []) {
            return $pattern;
        }
        $map = [];
        foreach ($args as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            $map['{' . $k . '}'] = match (true) {
                is_bool($v) => $v ? 'true' : 'false',
                is_float($v) => rtrim(rtrim(sprintf('%.6F', $v), '0'), '.'),
                is_scalar($v) => (string)$v,
                default => '',
            };
        }
        return strtr($pattern, $map);
    }
}
