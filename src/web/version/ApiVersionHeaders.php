<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

use dev\winterframework\core\web\cors\CorsPolicy;
use dev\winterframework\web\http\ResponseEntity;

/** The response headers of a versioned request (2.4+), pure and idempotent. */
final class ApiVersionHeaders {
    /** Names browsers may read through CORS when deprecations are configured. */
    public const DEPRECATION_HEADERS = ['Deprecation', 'Sunset', 'Link'];

    private function __construct() {
    }

    /** `Vary` for the header strategy: set on every response of a versioned path, errors included. */
    public static function applyVary(ResponseEntity $response, ApiVersioning $versioning): void {
        $vary = $versioning->varyHeader();
        if ($vary !== null) {
            CorsPolicy::addVary($response->getHeaders(), $vary);
        }
    }

    /**
     * `Deprecation`, `Sunset` and `Link` for a deprecated version. Link is
     * added next to an application's own Link header, once.
     */
    public static function applyDeprecation(ResponseEntity $response, ApiVersioning $versioning, ?ApiVersion $version): void {
        $entry = $version !== null ? $versioning->getDeprecation($version) : null;
        if ($entry === null) {
            return;
        }
        $headers = $response->getHeaders();
        foreach ($entry->headers() as $name => $value) {
            if ($name === 'Link') {
                if (!in_array($value, $headers->get('Link') ?? [], true)) {
                    $headers->add('Link', $value);
                }
            } else {
                $headers->set($name, $value);
            }
        }
    }
}
