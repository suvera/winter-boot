<?php
declare(strict_types=1);

namespace dev\winterframework\test\web\client;

/** One request as {@see RecordingTransport} received it. */
final class RecordedRequest {
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly bool $streamed,
    ) {
    }

    public function header(string $name): ?string {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    /** The JSON body decoded to an array (null when empty). */
    public function json(): mixed {
        return $this->body === null || $this->body === '' ? null : json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
