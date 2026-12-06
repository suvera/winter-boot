<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use Closure;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\resilience\support\CoSleep;
use dev\winterframework\resilience\support\FailureClassifier;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * The retry loop shared by #[Retryable] and RetryTemplate (2.4+).
 *
 * Logs carry the retry name, attempt numbers, delays and exception
 * classes only; exception messages appear at DEBUG. All per-call state is
 * local (one RetryContext per call), so one executor serves every
 * coroutine of a worker.
 */
final class RetryExecutor {
    use Wlf4p;

    public const MAX_METRIC_NAMES = 256;
    public const METRIC_CALLS = 'resilience_retry_calls';
    public const METRIC_ATTEMPTS = 'resilience_retry_attempts';
    private const MAX_KEPT_FAILURES = 10;

    /*
     * Per-process statics, never request data: $stopping is set once by the
     * workerExit hook of an exiting worker; the metric-name set is shared by
     * every executor of the worker so one cap bounds all label values.
     */
    private static bool $stopping = false;
    /** @var array<string, true> */
    private static array $metricNames = [];
    /** @var array<string, true> boot-time #[Retryable] names, always kept */
    private static array $pinnedNames = [];
    private static bool $capWarned = false;

    /** @var Closure(int): void */
    private Closure $sleeper;
    /** @var Closure(): ?PrometheusMetricRegistry|null */
    private ?Closure $metrics;

    public function __construct(?Closure $sleeper = null, ?Closure $metrics = null) {
        $this->sleeper = $sleeper ?? static function (int $ms): void {
            CoSleep::sleepMs($ms);
        };
        $this->metrics = $metrics;
    }

    /** Called by the workerExit hook: retries stop before their next sleep. */
    public static function markStopping(): void {
        self::$stopping = true;
    }

    public static function isStopping(): bool {
        return self::$stopping;
    }

    public static function pinMetricName(string $name): void {
        self::$pinnedNames[$name] = true;
    }

    /** @internal tests only */
    public static function resetStatics(): void {
        self::$stopping = false;
        self::$metricNames = [];
        self::$pinnedNames = [];
        self::$capWarned = false;
    }

    /** The metric label for a retry name: the name itself, or "other" past the cap. */
    public static function metricLabel(string $name): string {
        if (isset(self::$pinnedNames[$name]) || isset(self::$metricNames[$name])) {
            return $name;
        }
        if (count(self::$metricNames) < self::MAX_METRIC_NAMES) {
            self::$metricNames[$name] = true;
            return $name;
        }
        if (!self::$capWarned) {
            self::$capWarned = true;
            self::logWarning('Retry metric names reached ' . self::MAX_METRIC_NAMES
                . ' in this worker; further names are counted as "other"');
        }
        return 'other';
    }

    /**
     * @param callable(RetryContext): mixed $work
     * @param Closure(Throwable): ?array{0: string, 1: Closure(): mixed}|null $recoverFor
     *        the fallback label and handler for a failure (null = none); run only
     *        when retries end on a retryable failure
     * @param RetryListener[] $listeners
     * @param bool $wrapFailures throw RetryException instead of the last failure
     */
    public function run(
        string $name,
        RetryPolicy $policy,
        callable $work,
        ?Closure $recoverFor = null,
        array $listeners = [],
        bool $wrapFailures = false
    ): mixed {
        $ctx = new RetryContext($name);
        $max = $policy->maxAttempts();
        $failures = [];

        while (true) {
            $attempt = $ctx->nextAttempt();
            try {
                $result = $work($ctx);
            } catch (Throwable $t) {
                $failures[] = $t;
                if (count($failures) > self::MAX_KEPT_FAILURES) {
                    array_shift($failures);
                }

                if (!$policy->shouldRetry($t, $attempt)) {
                    $this->record($name, 'not_retryable');
                    if ($attempt > 1) {
                        self::logWarning('Retry \'' . $name . '\' stopped at attempt ' . $attempt . '/' . $max
                            . ': ' . $t::class . ' is not retryable');
                    }
                    throw $this->failure($name, $attempt, $failures, $t, $wrapFailures);
                }

                $reason = null;
                $delay = 0;
                if ($attempt >= $max) {
                    $reason = 'exhausted';
                } else {
                    $delay = $policy->backOff()->delayMs($attempt + 1);
                    $retryAfter = FailureClassifier::retryAfterMs($t, $policy->maxBackoffMs());
                    if ($retryAfter !== null) {
                        $delay = max($delay, $retryAfter);
                    }
                    $budget = $policy->maxElapsedMs();
                    if ($budget > 0 && $ctx->getElapsedMs() + $delay > $budget) {
                        $reason = 'exhausted';
                    } elseif (self::$stopping) {
                        $reason = 'aborted_shutdown';
                    }
                }

                if ($reason !== null) {
                    return $this->end($ctx, $name, $max, $reason, $t, $failures, $recoverFor, $listeners,
                        $wrapFailures);
                }

                self::logWarning('Retry \'' . $name . '\' attempt ' . $attempt . '/' . $max . ' failed with '
                    . $t::class . '; retrying in ' . $delay . ' ms');
                self::logDebug('Retry \'' . $name . '\' attempt ' . $attempt . ' failure: ' . $t->getMessage());
                foreach ($listeners as $l) {
                    self::notify($l, fn() => $l->onRetry($ctx, $t, $delay));
                }
                $this->incr(self::METRIC_ATTEMPTS, ['name' => self::metricLabel($name)]);
                ($this->sleeper)($delay);
                continue;
            }

            $this->record($name, $attempt === 1 ? 'success_first' : 'success_retry');
            foreach ($listeners as $l) {
                self::notify($l, fn() => $l->onSuccess($ctx, $result));
            }
            return $result;
        }
    }

    private function end(
        RetryContext $ctx,
        string $name,
        int $max,
        string $reason,
        Throwable $last,
        array $failures,
        ?Closure $recoverFor,
        array $listeners,
        bool $wrapFailures
    ): mixed {
        $attempts = $ctx->getAttempt();
        foreach ($listeners as $l) {
            self::notify($l, fn() => $l->onExhausted($ctx, $last));
        }
        $found = $recoverFor !== null ? $recoverFor($last) : null;
        $handler = $found[1] ?? null;
        $suffix = $handler !== null ? ', recovered by ' . $found[0] : '';
        if ($reason === 'aborted_shutdown') {
            self::logWarning('Retry \'' . $name . '\' stopped after attempt ' . $attempts . '/' . $max
                . ': worker is stopping' . $suffix);
        } else {
            self::logWarning('Retry \'' . $name . '\' exhausted after ' . $attempts . ' attempts ('
                . $ctx->getElapsedMs() . ' ms): ' . $last::class . $suffix);
        }

        if ($handler !== null) {
            $this->record($name, $reason === 'aborted_shutdown' ? 'aborted_shutdown' : 'recovered');
            return $handler();
        }
        $this->record($name, $reason);
        throw $this->failure($name, $attempts, $failures, $last, $wrapFailures);
    }

    private function failure(string $name, int $attempts, array $failures, Throwable $last, bool $wrap): Throwable {
        if (!$wrap || FailureClassifier::isNeverOverridable($last)) {
            return $last;
        }
        return new RetryException($name, $attempts, $failures);
    }

    private static function notify(RetryListener $l, Closure $call): void {
        try {
            $call();
        } catch (Throwable $e) {
            self::logWarning('RetryListener ' . $l::class . ' failed with ' . $e::class . '; ignored');
        }
    }

    private function record(string $name, string $outcome): void {
        $this->incr(self::METRIC_CALLS, ['name' => self::metricLabel($name), 'outcome' => $outcome]);
    }

    private function incr(string $metric, array $labels): void {
        if ($this->metrics === null) {
            return;
        }
        try {
            ($this->metrics)()?->incr($metric, $labels);
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . $metric . ': ' . $e::class);
        }
    }
}
