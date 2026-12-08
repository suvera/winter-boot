<?php
declare(strict_types=1);

namespace dev\winterframework\web\http;

use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\WinterException;

/**
 * The client IP of a request (2.4+). X-Forwarded-For is used only when the
 * TCP peer is a trusted proxy (winter.web.trustedProxies, CIDR list,
 * default empty = never). The header is walked right to left: trusted hops
 * are skipped and the first untrusted entry is the client. An invalid
 * entry stops the walk at the last trusted hop. Only the last 1 KB and the
 * last 20 entries are read (a partial entry at the cut is dropped), so a
 * client cannot hide behind a padded header. IPv6 clients are masked to a /prefix
 * (default 64) and IPv4-mapped IPv6 becomes IPv4.
 *
 * HttpRequest::getRemoteAddr() is unchanged: it stays the TCP peer.
 */
final class ClientIpResolver {
    public const MAX_HOPS = 20;
    public const MAX_HEADER_BYTES = 1024;

    /** @var array<int, array{0: string, 1: int}> binary network, prefix length */
    private array $trusted = [];

    /**
     * @param string[] $trustedProxies CIDRs or single addresses
     * @throws WinterException WINTER-RATE-0010 when an entry is not a CIDR
     */
    public function __construct(array $trustedProxies = [], private int $ipv6Prefix = 64) {
        foreach ($trustedProxies as $cidr) {
            $this->trusted[] = self::parseCidr((string)$cidr);
        }
        if ($ipv6Prefix < 1 || $ipv6Prefix > 128) {
            throw new WinterException('winter.resilience.ratelimit.ipv6Prefix must be 1..128')
                ->withWinterErrorCode(RateError::INVALID_TRUSTED_PROXIES);
        }
    }

    public static function fromProperties(PropertyContext $props): self {
        $list = $props->get('winter.web.trustedProxies', []);
        if (is_string($list)) {
            $list = $list === '' ? [] : explode(',', $list);
        }
        $list = array_values(array_filter(array_map(static fn($v) => trim((string)$v), is_array($list) ? $list : []),
            static fn($v) => $v !== ''));
        return new self($list, (int)$props->get('winter.resilience.ratelimit.ipv6Prefix', 64));
    }

    public function hasTrustedProxies(): bool {
        return $this->trusted !== [];
    }

    public function resolve(HttpRequest $request): string {
        // Every X-Forwarded-For line, in order: a proxy may add its own line instead of
        // appending to the client's, and the walk must see the proxy's value last.
        $lines = $this->trusted === [] ? null : $request->getHeader('X-Forwarded-For');
        $xff = $lines === null || $lines === [] ? null : implode(', ', $lines);
        return $this->resolveFrom((string)$request->getRemoteAddr(), $xff);
    }

    /** Pure form of resolve(): the TCP peer and the raw X-Forwarded-For value. */
    public function resolveFrom(string $peer, ?string $xff): string {
        $peer = self::normalise($peer);
        if ($xff === null || $xff === '' || !$this->isTrusted($peer)) {
            return $this->mask($peer);
        }
        // Proxies append on the right, so the entries that matter are the last ones:
        // a padded header is read from its last 1 KB and last 20 entries, not ignored.
        if (strlen($xff) > self::MAX_HEADER_BYTES) {
            $tail = substr($xff, -self::MAX_HEADER_BYTES);
            $comma = strpos($tail, ',');
            if ($comma === false) {
                return $this->mask($peer);
            }
            $xff = substr($tail, $comma + 1);
        }
        $hops = array_slice(explode(',', $xff), -self::MAX_HOPS);
        $client = $peer;
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $hop = self::normalise(trim($hops[$i]));
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;   // keep the last trusted hop
            }
            $client = $hop;
            if (!$this->isTrusted($hop)) {
                break;
            }
        }
        return $this->mask($client);
    }

    public function isTrusted(string $ip): bool {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($this->trusted as [$net, $bits]) {
            if (strlen($net) === strlen($bin) && self::prefixEquals($net, $bin, $bits)) {
                return true;
            }
        }
        return false;
    }

    private function mask(string $ip): string {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16 || $this->ipv6Prefix >= 128) {
            return $ip;
        }
        $masked = self::applyMask($bin, $this->ipv6Prefix);
        return inet_ntop($masked) . '/' . $this->ipv6Prefix;
    }

    /** IPv4-mapped IPv6 (::ffff:a.b.c.d) becomes a.b.c.d. */
    private static function normalise(string $ip): string {
        if (stripos($ip, '::ffff:') === 0) {
            $v4 = substr($ip, 7);
            if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $v4;
            }
        }
        return $ip;
    }

    /** @return array{0: string, 1: int} */
    private static function parseCidr(string $cidr): array {
        $parts = explode('/', $cidr, 2);
        $ip = self::normalise($parts[0]);
        $bin = @inet_pton($ip);
        $max = $bin === false ? 0 : strlen($bin) * 8;
        $bits = count($parts) === 2 ? $parts[1] : (string)$max;
        if ($bin === false || !ctype_digit($bits) || (int)$bits > $max) {
            // The entry is configuration, not request data: safe to name.
            throw new WinterException('winter.web.trustedProxies entry "' . $cidr . '" is not an IP address or CIDR')
                ->withWinterErrorCode(RateError::INVALID_TRUSTED_PROXIES);
        }
        return [self::applyMask($bin, (int)$bits), (int)$bits];
    }

    private static function applyMask(string $bin, int $bits): string {
        $out = '';
        for ($i = 0, $n = strlen($bin); $i < $n; $i++) {
            $keep = max(0, min(8, $bits - $i * 8));
            $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
            $out .= chr(ord($bin[$i]) & $mask);
        }
        return $out;
    }

    private static function prefixEquals(string $net, string $bin, int $bits): bool {
        return self::applyMask($bin, $bits) === $net;
    }
}
