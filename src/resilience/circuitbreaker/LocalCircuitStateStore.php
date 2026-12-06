<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\resilience\StoreScope;
use Swoole\Atomic\Long;
use Swoole\Table;

/**
 * The per-pod breaker store (2.4+): every worker of the pod sees one state.
 *
 * Per breaker, created in the master before the workers fork (so the names
 * are all known at startup):
 *  - a state word, a Swoole\Atomic\Long holding (version << 2) | state;
 *  - a details row in one Swoole\Table: pv (the version the details belong
 *    to), oa (openedAtMs), tl/td/tf/ts (trial permits left, trials done,
 *    failed, slow) and, per window bucket i, e{i} (its epoch) and the
 *    counters c{i} calls, f{i} failures, s{i} slow, r{i} refused.
 *
 * A transition is a compare-and-set on the word, allowed only once the
 * details of the read version are published (pv == version), so exactly one
 * worker wins each version and it alone writes the new details, with one
 * set(). Readers that see pv != version re-read once, then take the safe
 * reading; one that keeps seeing it for over a second publishes default
 * details itself (the winner died between its compare-and-set and its set()).
 * No Swoole\Lock: a lock held by a dying worker would wedge every worker.
 * Bucket counters use incr(); a stale bucket is reset with set(), which may
 * lose a few counts at a bucket boundary (fine for rates).
 */
final class LocalCircuitStateStore implements CircuitStateStore {
    public const REPAIR_AFTER_MS = 1000;

    private Table $table;
    /** @var array<string, Long> */
    private array $words = [];
    /** @var array<string, int> row key => when this process first saw unpublished details */
    private array $unpublishedSince = [];

    public function __construct(int $maxBreakers) {
        $this->table = new Table(max(64, $maxBreakers * 2));
        foreach (['pv', 'oa', 'tl', 'td', 'tf', 'ts'] as $col) {
            $this->table->column($col, Table::TYPE_INT, 8);
        }
        for ($i = 0; $i < CircuitConfig::BUCKETS; $i++) {
            foreach (['e', 'c', 'f', 's', 'r'] as $col) {
                $this->table->column($col . $i, Table::TYPE_INT, 8);
            }
        }
        $this->table->create();
    }

    /** At startup, in the master: the breaker starts CLOSED at version 0. */
    public function register(CircuitConfig $c): void {
        $key = self::key($c->name);
        if (isset($this->words[$key])) {
            return;
        }
        $this->words[$key] = new Long(0);
        $this->table->set($key, ['pv' => 0, 'oa' => 0, 'tl' => $c->halfOpenCalls]);
    }

    public function has(string $name): bool {
        return isset($this->words[self::key($name)]);
    }

    public function scope(): StoreScope {
        return StoreScope::POD;
    }

    public function snapshot(CircuitConfig $c, int $nowMs): CircuitSnapshot {
        $key = self::key($c->name);
        $word = $this->word($key);
        [$v, $state] = self::split($word->get());
        $row = $this->table->get($key) ?: [];
        if ((int)($row['pv'] ?? -1) !== $v) {
            [$v, $state] = self::split($word->get());
            $row = $this->table->get($key) ?: [];
        }
        if ((int)($row['pv'] ?? -1) !== $v) {
            $since = $this->unpublishedSince[$key] ??= $nowMs;
            if ($nowMs - $since <= self::REPAIR_AFTER_MS) {
                return new CircuitSnapshot($state, $v, false, $nowMs);
            }
            // The winner of version $v never published: publish defaults for it.
            $this->table->set($key, self::freshDetails($c, $v, $state, $nowMs));
            unset($this->unpublishedSince[$key]);
            $row = $this->table->get($key) ?: [];
            if ((int)($row['pv'] ?? -1) !== $v) {
                return new CircuitSnapshot($state, $v, false, $nowMs);
            }
        } else {
            unset($this->unpublishedSince[$key]);
        }
        $calls = $failures = $slow = $rejected = 0;
        $current = intdiv($nowMs, $c->bucketMs());
        for ($i = 0; $i < CircuitConfig::BUCKETS; $i++) {
            $e = (int)($row['e' . $i] ?? 0);
            if ($e > $current - CircuitConfig::BUCKETS && $e <= $current) {
                $calls += (int)$row['c' . $i];
                $failures += (int)$row['f' . $i];
                $slow += (int)$row['s' . $i];
                $rejected += (int)$row['r' . $i];
            }
        }
        return new CircuitSnapshot($state, $v, true, (int)$row['oa'], $calls, $failures, $slow, $rejected,
            (int)$row['td'], (int)$row['tf'], (int)$row['ts'], (int)$row['tl']);
    }

    public function record(CircuitConfig $c, int $version, bool $trial, int $nowMs,
                           int $calls, int $failures, int $slow, int $rejected = 0): void {
        $key = self::key($c->name);
        [$v, $state] = self::split($this->word($key)->get());
        if ($v !== $version || (int)$this->table->get($key, 'pv') !== $version) {
            return;   // admitted under an older version: says nothing about this one
        }
        if ($trial) {
            if ($state === CircuitState::HALF_OPEN) {
                $this->add($key, ['td' => $calls, 'tf' => $failures, 'ts' => $slow]);
            }
            return;
        }
        $bucket = intdiv($nowMs, $c->bucketMs());
        $i = $bucket % CircuitConfig::BUCKETS;
        if ((int)$this->table->get($key, 'e' . $i) !== $bucket) {
            $this->table->set($key, ['e' . $i => $bucket, 'c' . $i => 0, 'f' . $i => 0, 's' . $i => 0, 'r' . $i => 0]);
        }
        $this->add($key, ['c' . $i => $calls, 'f' . $i => $failures, 's' . $i => $slow, 'r' . $i => $rejected]);
    }

    public function transition(CircuitConfig $c, int $expectedVersion, CircuitState $to, int $nowMs): bool {
        $key = self::key($c->name);
        $word = $this->word($key);
        $w = $word->get();
        [$v] = self::split($w);
        if ($v !== $expectedVersion || (int)$this->table->get($key, 'pv') !== $expectedVersion) {
            return false;
        }
        if (!$word->cmpset($w, (($expectedVersion + 1) << 2) | $to->value)) {
            return false;
        }
        // The winner alone, right after its compare-and-set (neither call yields).
        $this->table->set($key, self::freshDetails($c, $expectedVersion + 1, $to, $nowMs));
        return true;
    }

    public function tryTrialPermit(CircuitConfig $c, int $version): bool {
        $key = self::key($c->name);
        [$v, $state] = self::split($this->word($key)->get());
        if ($v !== $version || $state !== CircuitState::HALF_OPEN || (int)$this->table->get($key, 'pv') !== $version) {
            return false;
        }
        if ($this->table->decr($key, 'tl') >= 0) {
            return true;
        }
        $this->table->incr($key, 'tl');   // none left: undo, so a later release is exact
        return false;
    }

    public function releaseTrialPermit(CircuitConfig $c, int $version): void {
        $key = self::key($c->name);
        [$v] = self::split($this->word($key)->get());
        if ($v === $version && (int)$this->table->get($key, 'pv') === $version) {
            $this->table->incr($key, 'tl');
        }
    }

    private static function freshDetails(CircuitConfig $c, int $version, CircuitState $state, int $nowMs): array {
        $row = ['pv' => $version, 'oa' => $nowMs, 'tl' => $c->halfOpenCalls, 'td' => 0, 'tf' => 0, 'ts' => 0];
        if ($state === CircuitState::CLOSED) {
            for ($i = 0; $i < CircuitConfig::BUCKETS; $i++) {
                $row['e' . $i] = 0;   // a new CLOSED period starts with an empty window
            }
        }
        return $row;
    }

    private function add(string $key, array $by): void {
        foreach ($by as $col => $n) {
            if ($n !== 0) {
                $this->table->incr($key, $col, $n);
            }
        }
    }

    private function word(string $key): Long {
        return $this->words[$key] ?? throw new CircuitBreakerException('Circuit breaker store has no breaker for this name');
    }

    /** @return array{0: int, 1: CircuitState} */
    private static function split(int $word): array {
        return [$word >> 2, CircuitState::from($word & 3)];
    }

    private static function key(string $name): string {
        return substr(hash('sha256', $name), 0, 32);
    }

    /** @internal tests: simulate a winner that died between its compare-and-set and its set() */
    public function bumpWordOnly(string $name, CircuitState $to): void {
        $word = $this->word(self::key($name));
        $w = $word->get();
        $word->cmpset($w, ((($w >> 2) + 1) << 2) | $to->value);
    }
}
