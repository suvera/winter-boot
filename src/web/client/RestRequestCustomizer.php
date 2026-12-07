<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

/**
 * Per-call hook of {@see RestTemplate} (2.4+): sees the method, the final URL
 * and the merged headers of every exchange() and exchangeStream() call and
 * returns the spec to send. Use it to add headers per call (relay a token,
 * insert an API version) without touching the template's shared defaults.
 *
 * A customizer may change headers, path and query only: RestTemplate refuses
 * a changed scheme, host or port (or added userinfo), because credentials are
 * attached by target host. Customizers run in the order they were added and
 * must be stateless (one template serves concurrent coroutines).
 */
interface RestRequestCustomizer {
    public function customize(RestRequestSpec $spec): RestRequestSpec;
}
