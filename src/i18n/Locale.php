<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

/**
 * An immutable, canonical locale (2.4+): a BCP 47 subset,
 * language[-Script][-REGION], e.g. "de", "de-AT", "zh-Hant-TW".
 * Variants and extensions are not supported.
 */
final class Locale implements \Stringable {

    private const PATTERN = '/^([A-Za-z]{2,3})(?:-([A-Za-z]{4}))?(?:-([A-Za-z]{2}|[0-9]{3}))?$/D';

    private function __construct(
        private readonly string $language,
        private readonly ?string $script,
        private readonly ?string $region,
    ) {
    }

    /** Parses and canonicalizes ("DE-at" → "de-AT", "de_AT" too); null when malformed. Never throws. */
    public static function parse(string $tag): ?self {
        if (strlen($tag) > 35 || preg_match(self::PATTERN, str_replace('_', '-', $tag), $m) !== 1) {
            return null;
        }
        return new self(
            strtolower($m[1]),
            ($m[2] ?? '') !== '' ? ucfirst(strtolower($m[2])) : null,
            ($m[3] ?? '') !== '' ? strtoupper($m[3]) : null,
        );
    }

    public function getLanguage(): string {
        return $this->language;
    }

    public function getScript(): ?string {
        return $this->script;
    }

    public function getRegion(): ?string {
        return $this->region;
    }

    /** "de-AT" */
    public function toTag(): string {
        return implode('-', array_filter([$this->language, $this->script, $this->region], fn($p) => $p !== null));
    }

    /** "de_AT": the bundle file suffix. */
    public function toFileSuffix(): string {
        return str_replace('-', '_', $this->toTag());
    }

    /**
     * This locale, then less specific ones:
     * de-Latn-AT → [de-Latn-AT, de-Latn, de-AT, de].
     *
     * @return Locale[]
     */
    public function fallbacks(): array {
        $out = [$this];
        if ($this->script !== null && $this->region !== null) {
            $out[] = new self($this->language, $this->script, null);
            $out[] = new self($this->language, null, $this->region);
        }
        if ($this->script !== null || $this->region !== null) {
            $out[] = new self($this->language, null, null);
        }
        return $out;
    }

    public function equals(Locale $other): bool {
        return $this->toTag() === $other->toTag();
    }

    public function __toString(): string {
        return $this->toTag();
    }
}
