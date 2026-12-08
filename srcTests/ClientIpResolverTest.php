<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\exception\code\RateError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\web\http\ClientIpResolver;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.2: client IP behind trusted proxies, failing closed against spoofed X-Forwarded-For. */
final class ClientIpResolverTest extends TestCase {

    public function testPeerUsedWhenNoTrustedProxies(): void {
        $r = new ClientIpResolver();
        $this->assertSame('198.51.100.4', $r->resolveFrom('198.51.100.4', '1.2.3.4'));
    }

    public function testXffIgnoredFromUntrustedPeer(): void {
        $r = new ClientIpResolver(['10.0.0.0/8']);
        $this->assertSame('198.51.100.4', $r->resolveFrom('198.51.100.4', '1.2.3.4'), 'a client cannot claim an IP');
    }

    public function testRightToLeftWalkSkipsTrusted(): void {
        $r = new ClientIpResolver(['10.0.0.0/8', '192.168.1.1']);
        // spoofed first entry, then the real client, then two trusted hops
        $this->assertSame('203.0.113.9', $r->resolveFrom('10.0.0.5', '6.6.6.6, 203.0.113.9, 192.168.1.1, 10.1.2.3'));
        $this->assertSame('203.0.113.9', $r->resolveFrom('10.0.0.5', '203.0.113.9'));
    }

    public function testInvalidEntryStopsWalk(): void {
        $r = new ClientIpResolver(['10.0.0.0/8']);
        $this->assertSame('10.1.1.1', $r->resolveFrom('10.0.0.5', 'garbage, 10.1.1.1'), 'the last trusted hop');
        $this->assertSame('10.0.0.5', $r->resolveFrom('10.0.0.5', 'not-an-ip'));
    }

    public function testOversizeHeaderIsReadFromTheRight(): void {
        // The proxy appends the real client after whatever the client sent: an oversized
        // header must not turn the client into the proxy (one shared rate-limit bucket).
        $r = new ClientIpResolver(['10.0.0.0/8']);
        $this->assertSame('2.2.2.2', $r->resolveFrom('10.0.0.5', str_repeat('1.1.1.1, ', 150) . '2.2.2.2'));
        $this->assertSame('3.3.3.3', $r->resolveFrom('10.0.0.5', implode(',', array_fill(0, 21, '3.3.3.3'))), 'over 20 hops');
        $this->assertSame('4.4.4.4', $r->resolveFrom('10.0.0.5', str_repeat('x', 5000) . ', 4.4.4.4, 10.0.0.9'), 'junk prefix');
        // Only the last 20 entries count: a client cannot reach past them.
        $hops = array_merge(['6.6.6.6'], array_fill(0, 20, '10.0.0.7'));
        $this->assertSame('10.0.0.7', $r->resolveFrom('10.0.0.5', implode(', ', $hops)), 'stops at the last trusted hop in range');
        // A cut that leaves no whole entry: the peer.
        $this->assertSame('10.0.0.5', $r->resolveFrom('10.0.0.5', str_repeat('9', 2000)));
    }

    public function testIpv6MaskedTo64(): void {
        $r = new ClientIpResolver();
        $this->assertSame('2001:db8:1:2::/64', $r->resolveFrom('2001:db8:1:2:aaaa:bbbb:cccc:dddd', null));
        $this->assertSame('2001:db8:1::/48', (new ClientIpResolver([], 48))->resolveFrom('2001:db8:1:2::9', null));
    }

    public function testIpv4MappedNormalised(): void {
        $r = new ClientIpResolver(['10.0.0.0/8']);
        $this->assertSame('192.0.2.1', $r->resolveFrom('::ffff:192.0.2.1', null));
        $this->assertSame('192.0.2.7', $r->resolveFrom('::ffff:10.0.0.1', '192.0.2.7'), 'a mapped trusted peer is trusted');
    }

    public function testBadCidrFailsBoot(): void {
        foreach (['10.0.0.0/33', 'nonsense', '2001:db8::/129', '10.0.0.0/x'] as $bad) {
            try {
                new ClientIpResolver([$bad]);
                $this->assertTrue(false, $bad . ' accepted');
            } catch (WinterException $e) {
                $this->assertSame(RateError::INVALID_TRUSTED_PROXIES, $e->getWinterErrorCode(), $bad);
            }
        }
        $this->assertTrue((new ClientIpResolver(['2001:db8::/32']))->isTrusted('2001:db8:ffff::1'));
        $this->assertFalse((new ClientIpResolver(['2001:db8::/32']))->isTrusted('2001:db9::1'));
    }
}
