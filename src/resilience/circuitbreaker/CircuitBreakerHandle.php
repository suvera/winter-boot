<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use Closure;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\resilience\support\FailureClassifier;
use dev\winterframework\util\Clock;
use dev\winterframework\util\concurrent\CancelledException;
use Throwable;

/**
 * One circuit breaker (2.4+), and its whole state machine; the store only
 * counts, compares-and-sets and hands out trial permits. Stateless per call:
 * a permitted call carries the version it was admitted under.
 *
 * Outcomes: success (normal return), failure (an exception matching
 * recordOn, or any \Exception when recordOn is empty, and every \Error) or
 * ignored (ignoreOn, 4xx client errors, remote 4xx except 408/429,
 * cancellation, and every ResilienceRejection: refused before the
 * dependency was reached). Slow (duration >= slowCallMs) is counted besides.
 */
final class CircuitBreakerHandle {

    /** @var Closure(): float */
    private Closure $random;

    /**
     * @param (Closure(CircuitConfig, CircuitState, CircuitState, CircuitSnapshot): void)|null $onTransition
     * @param (Closure(string, string): void)|null $onOutcome breaker name, outcome
     * @param (Closure(): float)|null $random a number in [0, 1) (ADAPTIVE)
     */
    public function __construct(
        private readonly CircuitConfig $config,
        private readonly CircuitStateStore $store,
        private readonly Clock $clock,
        private readonly ?Closure $onTransition = null,
        private readonly ?Closure $onOutcome = null,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
    }

    public function getConfig(): CircuitConfig {
        return $this->config;
    }

    public function getStore(): CircuitStateStore {
        return $this->store;
    }

    public function getState(): CircuitState {
        return $this->snapshot()->state;
    }

    public function snapshot(): CircuitSnapshot {
        return $this->store->snapshot($this->config, $this->clock->nowMs());
    }

    /**
     * Runs $call through the breaker. $fallback (when given) runs for a
     * refused call and for a recorded failure; it gets the exception and may
     * rethrow it. Ignored exceptions always propagate.
     *
     * @template T
     * @param callable(): T $call
     * @param (callable(Throwable): T)|null $fallback
     * @return T
     */
    public function execute(callable $call, ?callable $fallback = null): mixed {
        try {
            [$version, $trial] = $this->acquire();
        } catch (CallNotPermittedException $e) {
            $this->outcome('not_permitted');
            if ($fallback === null) {
                throw $e;
            }
            $value = $fallback($e);   // may rethrow when the fallback does not take $e
            $this->outcome('fallback');
            return $value;
        }
        $start = $this->clock->nowMs();
        try {
            $result = $call();
        } catch (Throwable $t) {
            $slow = $this->isSlow($start);
            if (!$this->isFailure($t)) {
                $this->outcome('ignored');
                if ($trial) {
                    $this->store->releaseTrialPermit($this->config, $version);
                }
                throw $t;
            }
            $this->onResult($version, $trial, true, $slow);
            if ($fallback === null) {
                throw $t;
            }
            $value = $fallback($t);   // may rethrow when the fallback does not take $t
            $this->outcome('fallback');
            return $value;
        }
        $this->onResult($version, $trial, false, $this->isSlow($start));
        return $result;
    }

    /**
     * Permission for one call: [version, isTrial].
     *
     * @return array{0: int, 1: bool}
     * @throws CallNotPermittedException
     */
    public function acquire(): array {
        $c = $this->config;
        $now = $this->clock->nowMs();
        $s = $this->store->snapshot($c, $now);
        if ($c->mode === CircuitBreakerMode::ADAPTIVE) {
            $requests = $s->calls + $s->rejected;
            $accepts = $s->calls - $s->failures;
            // Fewer than minimumCalls real calls in the window: too little to judge, refuse nothing.
            $p = $s->calls < $c->minimumCalls ? 0.0
                : max(0.0, ($requests - $c->adaptiveK * $accepts) / ($requests + 1));
            if ($p > 0 && ($this->random)() < $p) {
                $this->store->record($c, $s->version, false, $now, 0, 0, 0, 1);
                throw new CallNotPermittedException($c->name, 1);
            }
            return [$s->version, false];
        }
        if ($s->state === CircuitState::CLOSED) {
            return [$s->version, false];
        }
        if ($s->state === CircuitState::OPEN) {
            $left = $s->openedAtMs + $c->openSeconds * 1000 - $now;
            if (!$s->published || $left > 0) {
                throw new CallNotPermittedException($c->name, $s->published ? (int)ceil($left / 1000) : 1);
            }
            if ($this->move($s, CircuitState::HALF_OPEN, $now)) {
                $s = $this->store->snapshot($c, $now);
            } else {
                $s = $this->store->snapshot($c, $now);   // someone else moved it: re-read
                if ($s->state === CircuitState::CLOSED) {
                    return [$s->version, false];
                }
            }
            if ($s->state !== CircuitState::HALF_OPEN) {
                throw new CallNotPermittedException($c->name, 1);
            }
        }
        // HALF_OPEN
        if ($s->published && $now - $s->openedAtMs > $c->halfOpenDeadlineMs()
            && $s->trialsOutstanding($c->halfOpenCalls) > 0) {
            // A trial never reported back (worker recycled mid-call): open again. Trials that
            // all came back keep HALF_OPEN waiting for more calls, however quiet the dependency.
            $this->move($s, CircuitState::OPEN, $now);
            throw new CallNotPermittedException($c->name, $c->openSeconds);
        }
        if ($this->store->tryTrialPermit($c, $s->version)) {
            return [$s->version, true];
        }
        throw new CallNotPermittedException($c->name, 1);
    }

    /** Records one finished call admitted by acquire(), then moves the state if a threshold is crossed. */
    public function onResult(int $version, bool $trial, bool $failed, bool $slow): void {
        $c = $this->config;
        $now = $this->clock->nowMs();
        $this->outcome($failed ? 'failure' : 'success');
        if ($slow) {
            $this->outcome('slow');
        }
        $this->store->record($c, $version, $trial, $now, 1, $failed ? 1 : 0, $slow ? 1 : 0);
        if ($c->mode === CircuitBreakerMode::ADAPTIVE) {
            return;
        }
        $s = $this->store->snapshot($c, $now);
        if ($s->version !== $version || !$s->published) {
            return;
        }
        if (!$trial && $s->state === CircuitState::CLOSED) {
            if ($s->calls >= $c->minimumCalls && $this->tripped($s->calls, $s->failures, $s->slow)) {
                $this->move($s, CircuitState::OPEN, $now);
            }
            return;
        }
        if ($trial && $s->state === CircuitState::HALF_OPEN && $s->trialDone >= $c->halfOpenCalls) {
            $this->move($s, $this->tripped($s->trialDone, $s->trialFailures, $s->trialSlow)
                ? CircuitState::OPEN : CircuitState::CLOSED, $now);
        }
    }

    /** Ops: open now (restarts openSeconds). */
    public function forceOpen(): bool {
        $s = $this->snapshot();
        return $this->move($s, CircuitState::OPEN, $this->clock->nowMs());
    }

    /** Ops: close now, with an empty window. */
    public function reset(): bool {
        $s = $this->snapshot();
        return $this->move($s, CircuitState::CLOSED, $this->clock->nowMs());
    }

    /** Whether $t counts against the dependency (false: ignored, neither success nor failure). */
    public function isFailure(Throwable $t): bool {
        $c = $this->config;
        if ($t instanceof ResilienceRejection || $t instanceof CancelledException) {
            return false;
        }
        foreach ($c->ignoreOn as $cls) {
            if ($t instanceof $cls) {
                return false;
            }
        }
        if ($t instanceof \Error) {
            return true;
        }
        if ($c->recordOn !== []) {
            foreach ($c->recordOn as $cls) {
                if ($t instanceof $cls) {
                    return true;
                }
            }
            return false;
        }
        return !FailureClassifier::isClientError($t) && !FailureClassifier::isRemoteClientError($t);
    }

    private function tripped(int $calls, int $failures, int $slow): bool {
        $c = $this->config;
        if ($calls <= 0) {
            return false;
        }
        return $failures * 100 >= $c->failureRateThreshold * $calls
            || ($c->slowCallMs > 0 && $slow * 100 >= $c->slowCallRateThreshold * $calls);
    }

    private function isSlow(int $startMs): bool {
        return $this->config->slowCallMs > 0 && $this->clock->nowMs() - $startMs >= $this->config->slowCallMs;
    }

    private function move(CircuitSnapshot $from, CircuitState $to, int $now): bool {
        if (!$this->store->transition($this->config, $from->version, $to, $now)) {
            return false;
        }
        if ($this->onTransition !== null) {
            ($this->onTransition)($this->config, $from->state, $to, $from);
        }
        return true;
    }

    private function outcome(string $outcome): void {
        if ($this->onOutcome !== null) {
            ($this->onOutcome)($this->config->name, $outcome);
        }
    }
}
