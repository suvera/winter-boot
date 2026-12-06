<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit\store;

use dev\winterframework\resilience\ratelimit\RateLimitAlgorithm;
use dev\winterframework\resilience\ratelimit\RateLimitDecision;
use dev\winterframework\resilience\ratelimit\RateLimitMath;
use dev\winterframework\resilience\ratelimit\RateLimitSpec;
use dev\winterframework\resilience\ratelimit\RateLimitStore;
use dev\winterframework\resilience\StoreScope;
use dev\winterframework\util\Clock;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\util\SystemClock;
use Swoole\Table;

/**
 * Sliding-window counters for ONE pod (2.4+): a Swoole\Table created in
 * the master before the server starts, shared by all workers of the pod.
 * Table::incr/decr are atomic across processes and never yield.
 *
 * Rows are keyed "{hash}:{window}:{windowSeconds}" (at most 56 bytes), so
 * the sweeper knows when a row is stale without extra columns. When the
 * table is full a new key cannot be inserted: that request counts against
 * its limiter's overflow row, created at boot, so a key flood neither
 * evicts tracked clients nor bypasses the limit.
 */
final class LocalRateLimitStore implements RateLimitStore {
    use Wlf4p;

    public const HEADROOM = 0.65;
    public const SWEEP_BUDGET = 50000;

    private Table $table;
    private bool $cursorStarted = false;
    private int $overflowWarnedAt = 0;
    private int $overflowCount = 0;
    private Clock $clock;

    public function __construct(int $maxKeys = 100000, ?Clock $clock = null) {
        $this->clock = $clock ?? new SystemClock();
        $this->table = new Table(self::rowsFor($maxKeys));
        $this->table->column('c', Table::TYPE_INT);
        $this->table->column('w', Table::TYPE_INT);
        $this->table->create();
    }

    /** Two windows per key, with headroom for Swoole's hash conflicts. */
    public static function rowsFor(int $maxKeys): int {
        $need = (int)ceil(max(1, $maxKeys) * 2 / self::HEADROOM);
        $rows = 64;
        while ($rows < $need) {
            $rows <<= 1;
        }
        return $rows;
    }

    public static function overflowKey(string $limiter): string {
        return 'o:' . substr(hash('sha256', $limiter), 0, 32);
    }

    /** Pre-creates the limiter's overflow row (boot, in the master). */
    public function ensureOverflowRow(string $limiter): void {
        $k = self::overflowKey($limiter);
        if (!$this->table->exists($k)) {
            $this->table->set($k, ['c' => 0, 'w' => 0]);
        }
    }

    public function getSize(): int {
        return $this->table->getSize();
    }

    public function getMemorySize(): int {
        return $this->table->getMemorySize();
    }

    public function count(): int {
        return $this->table->count();
    }

    /** Requests counted against an overflow row in this process. */
    public function getOverflowCount(): int {
        return $this->overflowCount;
    }

    public function scope(): StoreScope {
        return StoreScope::POD;
    }

    public function supports(RateLimitAlgorithm $a): bool {
        return $a === RateLimitAlgorithm::SLIDING_WINDOW;
    }

    public function acquire(RateLimitSpec $spec, string $hashedKey, int $cost): RateLimitDecision {
        $now = $this->clock->nowMs();
        $winMs = $spec->windowSeconds * 1000;
        $w = RateLimitMath::window($now, $winMs);
        $curKey = $hashedKey . ':' . $w . ':' . $spec->windowSeconds;

        $curr = @$this->table->incr($curKey, 'c', $cost);
        if ($curr === false) {
            return $this->acquireOverflow($spec, $w, $now, $winMs, $cost);
        }
        $prevRow = $this->table->get($hashedKey . ':' . ($w - 1) . ':' . $spec->windowSeconds, 'c');
        $prev = is_int($prevRow) ? $prevRow : 0;
        [$ok, $remaining, $reset, $retry] = RateLimitMath::slidingWindow($spec->limit, $winMs, $now, $prev, $curr, $cost);
        if (!$ok) {
            $this->table->decr($curKey, 'c', $cost);
        }
        return new RateLimitDecision($ok, $spec->limit, $remaining, $reset, $retry, 'local');
    }

    private function acquireOverflow(RateLimitSpec $spec, int $w, int $now, int $winMs, int $cost): RateLimitDecision {
        $this->overflowCount++;
        if ($now - $this->overflowWarnedAt >= 60000) {
            $this->overflowWarnedAt = $now;
            self::logWarning('Rate-limit table full (' . $this->table->getSize() . ' rows): new clients of limiter \''
                . $spec->name . '\' share its overflow bucket; raise winter.resilience.ratelimit.local.maxKeys');
        }
        $k = self::overflowKey($spec->name);
        $row = $this->table->get($k);
        if (!is_array($row) || $row['w'] !== $w) {
            $this->table->set($k, ['c' => 0, 'w' => $w]);   // a few counts may be lost at the boundary
        }
        $curr = @$this->table->incr($k, 'c', $cost);
        if ($curr === false) {
            // No overflow row (a limiter declared after the table filled): still limited, never unlimited.
            return new RateLimitDecision(false, $spec->limit, 0, 1, 1, 'local');
        }
        [$ok, $remaining, $reset, $retry] = RateLimitMath::slidingWindow($spec->limit, $winMs, $now, 0, $curr, $cost);
        if (!$ok) {
            $this->table->decr($k, 'c', $cost);
        }
        return new RateLimitDecision($ok, $spec->limit, $remaining, $reset, $retry, 'local');
    }

    /**
     * Deletes stale rows, visiting at most $budget rows per call (one
     * sweeper per pod: HTTP worker 0). The table's cursor is per process
     * and continues where the last call stopped; stale keys are deleted
     * after the slice, because deleting while iterating skips rows.
     *
     * @return int rows deleted
     */
    public function sweep(int $budget = self::SWEEP_BUDGET): int {
        if (!$this->cursorStarted || !$this->table->valid()) {
            $this->table->rewind();
            $this->cursorStarted = true;
        }
        $now = $this->clock->nowMs();
        $stale = [];
        for ($n = 0; $n < $budget && $this->table->valid(); $n++) {
            $key = (string)$this->table->key();
            if (self::isStale($key, $now)) {
                $stale[] = $key;
            }
            $this->table->next();
        }
        foreach ($stale as $key) {
            $this->table->del($key);
        }
        return count($stale);
    }

    /** A window row is stale once the window after it has ended too. Overflow rows never are. */
    public static function isStale(string $key, int $nowMs): bool {
        $parts = explode(':', $key);
        if (count($parts) !== 3 || $parts[0] === 'o') {
            return false;
        }
        $winMs = (int)$parts[2] * 1000;
        return $winMs > 0 && ((int)$parts[1] + 2) * $winMs <= $nowMs;
    }
}
