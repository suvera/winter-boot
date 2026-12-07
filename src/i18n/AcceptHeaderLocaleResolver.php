<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use dev\winterframework\web\http\HttpRequest;

/**
 * The best supported locale named by Accept-Language (RFC 9110 §12.5.4,
 * RFC 4647 lookup), fail closed (2.4+): an over-long header is ignored,
 * not cut; only the first maxEntries ranges count; malformed ranges, "*"
 * and q=0 are skipped. The client's text is only compared, never echoed.
 */
final class AcceptHeaderLocaleResolver implements LocaleResolver {

    private const RANGE = '/^\s*([A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*|\*)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/D';

    /** @param Locale[] $supported */
    public function __construct(
        private readonly array $supported,
        private readonly int $maxLength = 256,
        private readonly int $maxEntries = 10,
    ) {
    }

    public function resolve(HttpRequest $request): ?Locale {
        $header = $request->getHeaders()->getFirst('Accept-Language');
        return $header === null ? null : $this->fromHeader($header);
    }

    public function fromHeader(string $header): ?Locale {
        if ($header === '' || strlen($header) > $this->maxLength) {
            return null;
        }
        $ranges = [];
        foreach (array_slice(explode(',', $header), 0, $this->maxEntries) as $i => $part) {
            if (preg_match(self::RANGE, $part, $m) !== 1 || $m[1] === '*') {
                continue;
            }
            $q = isset($m[2]) && $m[2] !== '' ? (float)$m[2] : 1.0;
            if ($q <= 0.0) {
                continue;
            }
            $ranges[] = [$q, $i, $m[1]];
        }
        // Highest q first; equal q keeps header order.
        usort($ranges, fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        foreach ($ranges as [, , $tag]) {
            $locale = Locale::parse($tag);
            $match = $locale === null ? null : self::match($locale, $this->supported);
            if ($match !== null) {
                return $match;
            }
        }
        return null;
    }

    /**
     * The allowlist's own Locale for $locale or its first fallback that
     * is supported; null when none is.
     *
     * @param Locale[] $supported
     */
    public static function match(Locale $locale, array $supported): ?Locale {
        foreach ($locale->fallbacks() as $candidate) {
            foreach ($supported as $s) {
                if ($s->equals($candidate)) {
                    return $s;
                }
            }
        }
        return null;
    }
}
