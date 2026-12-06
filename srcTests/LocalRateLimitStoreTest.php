<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\ratelimit\store\LocalRateLimitStore;
use dev\winterframework\util\Clock;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.4: the per-pod Swoole\Table store, its overflow bucket and sweeper (one process). */
final class LocalRateLimitStoreTest extends TestCase {

    private static function clock(int $ms): Clock {
        return new class($ms) implements Clock {
            public function __construct(public int $ms) {
            }

            public function nowMs(): int {
                return $this->ms;
            }
        };
    }

    public function testRejectedRequestsNotCounted(): void {
        $clock = self::clock(60000 * 10);
        $s = new LocalRateLimitStore(100, $clock);
        $spec = new RateLimitSpec('t', 3, 60);
        $allowed = 0;
        for ($i = 0; $i < 10; $i++) {
            $allowed += $s->acquire($spec, 'k', 1)->allowed ? 1 : 0;
        }
        $this->assertSame(3, $allowed);
        $clock->ms += 60000 * 2;   // two windows later the old counts have no weight
        $this->assertTrue($s->acquire($spec, 'k', 1)->allowed, 'denials did not keep the client locked out');
    }

    public function testPreviousWindowWeighs(): void {
        $clock = self::clock(60000 * 10 + 59000);
        $s = new LocalRateLimitStore(100, $clock);
        $spec = new RateLimitSpec('t', 4, 60);
        for ($i = 0; $i < 4; $i++) {
            $s->acquire($spec, 'k', 1);
        }
        $clock->ms = 60000 * 11 + 15000;   // previous 4 x 0.75 = 3
        $this->assertTrue($s->acquire($spec, 'k', 1)->allowed);
        $d = $s->acquire($spec, 'k', 1);
        $this->assertFalse($d->allowed);
        $this->assertTrue($d->retryAfterSeconds >= 1);
    }

    public function testOverflowKeyWhenTableFull(): void {
        $clock = self::clock(60000 * 10);
        $s = new LocalRateLimitStore(10, $clock);   // a small table
        $spec = new RateLimitSpec('flood', 5, 60);
        $s->ensureOverflowRow('flood');
        $this->assertTrue($s->acquire($spec, 'tracked', 1)->allowed);
        for ($i = 0; $i < 2000; $i++) {
            $s->acquire($spec, 'k' . $i, 1);   // rotating keys fill the table
        }
        $this->assertTrue($s->getOverflowCount() > 0, 'new keys went to the overflow bucket');
        $this->assertTrue($s->acquire($spec, 'tracked', 1)->allowed, 'a tracked client still counts in its own row');
        $this->assertFalse($s->acquire($spec, 'brand-new-' . bin2hex(random_bytes(4)), 1)->allowed,
            'the shared overflow bucket is limited, never unlimited');
    }

    public function testSweeperDeletesStaleWindowsAcrossTicks(): void {
        $clock = self::clock(60000 * 10);
        $s = new LocalRateLimitStore(5000, $clock);
        $spec = new RateLimitSpec('s', 100, 60);
        $s->ensureOverflowRow('s');
        for ($i = 0; $i < 3000; $i++) {
            $s->acquire($spec, 'old' . $i, 1);
        }
        $clock->ms += 60000 * 2;
        for ($i = 0; $i < 1000; $i++) {
            $s->acquire($spec, 'new' . $i, 1);
        }
        $deleted = 0;
        for ($tick = 0; $tick < 4; $tick++) {
            $deleted += $s->sweep(1500);
        }
        $this->assertSame(3000, $deleted, 'every stale row, none skipped');
        $this->assertSame(1001, $s->count(), 'current rows and the overflow row stay');
    }

    public function testStaleRule(): void {
        $this->assertFalse(LocalRateLimitStore::isStale('o:abc', PHP_INT_MAX));
        $this->assertFalse(LocalRateLimitStore::isStale('h:10:60', 11 * 60000));
        $this->assertTrue(LocalRateLimitStore::isStale('h:10:60', 12 * 60000));
        $this->assertSame(524288, LocalRateLimitStore::rowsFor(100000));
    }
}
