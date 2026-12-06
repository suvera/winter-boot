<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\web\http\ResponseEntity;

/**
 * IETF draft-ietf-httpapi-ratelimit-headers (2.4+):
 *   RateLimit-Policy: "api";q=100;w=60
 *   RateLimit: "api";r=42;t=17
 * The policy lists every limit of the request; RateLimit shows the
 * tightest (fewest remaining). A limit without an explicit name is
 * labelled "default", so class and method names never reach clients.
 */
final class RateLimitHeaders {
    private function __construct() {
    }

    /**
     * @param array<int, array{0: string, 1: RateLimitSpec, 2: RateLimitDecision}> $entries label, spec, decision
     * @return array<string, string>
     */
    public static function of(array $entries): array {
        if ($entries === []) {
            return [];
        }
        $policies = [];
        $tight = null;
        foreach ($entries as [$label, $spec, $d]) {
            $policies[] = self::item($label) . ';q=' . $spec->limit . ';w=' . $spec->windowSeconds;
            if ($tight === null || $d->remaining < $tight[1]->remaining) {
                $tight = [$label, $d];
            }
        }
        return [
            'RateLimit-Policy' => implode(', ', $policies),
            'RateLimit' => self::item($tight[0]) . ';r=' . max(0, $tight[1]->remaining)
                . ';t=' . max(0, $tight[1]->allowed ? $tight[1]->resetSeconds : $tight[1]->retryAfterSeconds),
        ];
    }

    /** @param array<string, string> $headers */
    public static function apply(ResponseEntity $response, array $headers): void {
        foreach ($headers as $k => $v) {
            $response->withHeader($k, $v);
        }
    }

    private static function item(string $label): string {
        return '"' . addcslashes($label, '"\\') . '"';
    }
}
