<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use dev\winterframework\web\client\StreamExchangeResult;

/** The answer to one {@see ClientRequest}: status, headers, body ('' for streams). */
final class ClientResponse {
    /** @param array<string, string[]> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly ?StreamExchangeResult $stream = null,
    ) {
    }

    public function getHeader(string $name): ?string {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp((string)$k, $name) === 0) {
                return is_array($v) ? (isset($v[0]) ? (string)$v[0] : null) : (string)$v;
            }
        }
        return null;
    }
}
