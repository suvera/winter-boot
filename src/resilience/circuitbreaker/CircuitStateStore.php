<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\resilience\StoreScope;

/**
 * Where a breaker's state and counts live (2.4+). A store only counts,
 * compares-and-sets and hands out trial permits; CircuitBreakerHandle owns
 * the state machine, so every store behaves the same.
 *
 * The state has a version that grows by one on every transition. Outcomes
 * carry the version their call was admitted under: a store drops outcomes
 * of an older version, so a slow call admitted while CLOSED never counts
 * as a half-open trial, and calls of an old CLOSED period never count
 * in a new one.
 */
interface CircuitStateStore {
    public function snapshot(CircuitConfig $c, int $nowMs): CircuitSnapshot;

    /**
     * Adds outcomes admitted under $version: to the window buckets (CLOSED,
     * $trial false) or to the trial counters (HALF_OPEN, $trial true).
     * $rejected counts calls refused without reaching the dependency (ADAPTIVE).
     */
    public function record(CircuitConfig $c, int $version, bool $trial, int $nowMs,
                           int $calls, int $failures, int $slow, int $rejected = 0): void;

    /**
     * Moves the breaker from $expectedVersion to $to (version + 1): true for
     * the single winner only. The winner starts new details: openedAtMs =
     * $nowMs, halfOpenCalls trial permits, zero trial counters and, for
     * CLOSED, an empty window.
     */
    public function transition(CircuitConfig $c, int $expectedVersion, CircuitState $to, int $nowMs): bool;

    /** Takes one trial permit of HALF_OPEN $version; false when none is left. */
    public function tryTrialPermit(CircuitConfig $c, int $version): bool;

    /** Gives a trial permit back (its call ended in an ignored exception). */
    public function releaseTrialPermit(CircuitConfig $c, int $version): void;

    public function scope(): StoreScope;
}
