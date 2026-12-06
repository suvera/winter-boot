<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/**
 * Hashes limiter keys (2.4+): HMAC-SHA256 of "limiter\0source\0raw" with
 * winter.resilience.ratelimit.keySecret, truncated to 32 hex characters.
 * Raw keys (IPs, usernames, header values) are never stored or logged.
 */
final class KeyHasher {
    public const DEFAULT_SECRET = 'winter-rate-limit';

    public function __construct(private readonly string $secret = '') {
    }

    public function hash(string $limiter, string $source, string $raw): string {
        return substr(hash_hmac('sha256', $limiter . "\0" . $source . "\0" . $raw,
            $this->secret !== '' ? $this->secret : self::DEFAULT_SECRET), 0, 32);
    }

    /** First 8 hex characters of SHA-256 of the secret, logged at boot so pods with different secrets stand out. */
    public function fingerprint(): string {
        return $this->secret === '' ? 'none' : substr(hash('sha256', $this->secret), 0, 8);
    }
}
