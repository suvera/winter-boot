<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

/**
 * Parses "1", "1.2", "1.2.3", optionally prefixed "v"/"V" (2.4+). Fails
 * closed before any regex: at most 32 bytes, digits, dots and a leading v
 * only, each part at most 6 digits. Missing parts are 0.
 */
final class SemanticApiVersionParser {
    public const MAX_LENGTH = 32;

    private function __construct() {
    }

    /** @throws InvalidApiVersionException */
    public static function parse(string $raw): ApiVersion {
        $v = self::tryParse($raw);
        if ($v === null) {
            throw new InvalidApiVersionException();
        }
        return $v;
    }

    public static function tryParse(string $raw): ?ApiVersion {
        if ($raw === '' || strlen($raw) > self::MAX_LENGTH || strspn($raw, 'vV0123456789.') !== strlen($raw)) {
            return null;
        }
        if (preg_match('/^[vV]?([0-9]{1,6})(?:\.([0-9]{1,6}))?(?:\.([0-9]{1,6}))?$/D', $raw, $m) !== 1) {
            return null;
        }
        return new ApiVersion((int)$m[1], (int)($m[2] ?? 0), (int)($m[3] ?? 0));
    }

    /** A mapping declaration: a version, optionally followed by "+" (baseline). */
    public static function tryParseRequirement(string $raw): ?ApiVersionRequirement {
        $raw = trim($raw);
        $baseline = str_ends_with($raw, '+');
        $v = self::tryParse($baseline ? substr($raw, 0, -1) : $raw);
        return $v === null ? null : new ApiVersionRequirement($v, $baseline);
    }
}
