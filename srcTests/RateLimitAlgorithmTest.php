<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\resilience\ratelimit\KeyHasher;
use dev\winterframework\resilience\ratelimit\RateLimitMath;
use winterBootTests\Support\TestCase;

/** Doc 07 §6.2-6.3: sliding window and token bucket arithmetic; key hashing. */
final class RateLimitAlgorithmTest extends TestCase {

    public function testSlidingWindowEstimate(): void {
        // limit 10 / 60 s; 15 s into the window the previous window weighs 0.75.
        $at15 = 60000 * 100 + 15000;
        [$ok, $rem] = RateLimitMath::slidingWindow(10, 60000, $at15, 8, 3, 1);   // 6 + 3 = 9
        $this->assertTrue($ok);
        $this->assertSame(1, $rem);
        [$ok, $rem, , $retry] = RateLimitMath::slidingWindow(10, 60000, $at15, 8, 5, 1);   // 6 + 5 = 11
        $this->assertFalse($ok);
        $this->assertSame(0, $rem);
        // 6 + 4 + 1 - 10 = 1 request of previous-window weight (8/60 per s) to decay: 7.5 s -> 8
        $this->assertSame(8, $retry);
        [$ok, , , $retry] = RateLimitMath::slidingWindow(10, 60000, $at15, 0, 11, 1);
        $this->assertFalse($ok);
        $this->assertSame(45, $retry, 'the current window alone is over: wait for it to roll');
    }

    public function testRetryAfterNeverZeroOnDeny(): void {
        $end = 60000 * 7 + 59999;
        [$ok, , , $retry] = RateLimitMath::slidingWindow(1, 60000, $end, 0, 2, 1);
        $this->assertFalse($ok);
        $this->assertSame(1, $retry);
    }

    public function testTokenBucketRefillAndBurst(): void {
        // 10 per 10 s (1 per s), capacity 5.
        [$ok, $left] = RateLimitMath::tokenBucket(5, 10, 10000, 0.0, 0, 100000, 1);
        $this->assertTrue($ok);
        $this->assertSame(4.0, $left, 'refill is capped at the burst');
        [$ok, , $retry] = RateLimitMath::tokenBucket(5, 10, 10000, 0.2, 1000, 1000, 1);
        $this->assertFalse($ok);
        $this->assertSame(1, $retry);
        [$ok] = RateLimitMath::tokenBucket(5, 10, 10000, 0.2, 1000, 1800, 1);
        $this->assertTrue($ok, '0.2 + 0.8 tokens after 800 ms');
    }

    public function testKeyHashLengthFitsTableKey(): void {
        $h = (new KeyHasher())->hash('a-limiter-with-a-long-name', 'ip', '2001:db8::/64');
        $this->assertSame(32, strlen($h));
        $this->assertTrue(strlen($h . ':' . PHP_INT_MAX . ':86400') <= 63);
    }

    public function testDifferentLimitersSourcesAndSecretsDifferentHashes(): void {
        $k = new KeyHasher();
        $this->assertFalse($k->hash('a', 'ip', '1.1.1.1') === $k->hash('b', 'ip', '1.1.1.1'));
        $this->assertFalse($k->hash('a', 'ip', '1.1.1.1') === $k->hash('a', 'header', '1.1.1.1'));
        $this->assertFalse($k->hash('a', 'ip', '1.1.1.1') === (new KeyHasher('s3cret'))->hash('a', 'ip', '1.1.1.1'));
        $this->assertSame((new KeyHasher('s'))->hash('a', 'ip', 'x'), (new KeyHasher('s'))->hash('a', 'ip', 'x'), 'same on every pod');
    }

    public function testRawKeyNotInOutput(): void {
        $k = new KeyHasher('secret');
        $this->assertFalse(str_contains($k->hash('login', 'header', 'alice@example.com'), 'alice'));
        $this->assertSame(8, strlen($k->fingerprint()));
        $this->assertFalse(str_contains($k->fingerprint(), 'secret'));
    }
}
