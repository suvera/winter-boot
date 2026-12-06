<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

/** Pure helpers for shared fire times and lease lengths (doc 05 §6.4). */
final class FireGrid {
    private function __construct() {
    }

    /**
     * First point of the epoch-aligned grid (k × rate, Unix seconds) that is
     * >= now + initialDelay, so pods booted at different times share fires.
     */
    public static function epochGridFirst(int $now, int $initialDelay, int $rate): int {
        $notBefore = $now + max(0, $initialDelay);
        return intdiv($notBefore + $rate - 1, $rate) * $rate;
    }

    /** The grid point after $fire that is later than $now. */
    public static function epochGridNext(int $fire, int $now, int $rate): int {
        $next = $fire + $rate;
        if ($next <= $now) {
            $next += (intdiv($now - $next, $rate) + 1) * $rate;
        }
        return $next;
    }

    /** Smallest gap between fires: the rate, or CronExpression::minGapSeconds(). */
    public static function minGapSeconds(ScheduledTaskDefinition $def): int {
        return match ($def->kind) {
            ScheduledTaskDefinition::KIND_CRON => $def->cron->minGapSeconds(),
            ScheduledTaskDefinition::KIND_FIXED_RATE => $def->fixedRate,
            default => $def->fixedDelay,
        };
    }

    /**
     * Default lockAtLeastFor: max(5, minGap / 2), halved again when that
     * reaches minGap, and kept below lockAtMostFor. With minGap >= 2 it is
     * always >= 1 and < minGap.
     */
    public static function autoAtLeastFor(int $minGap, int $atMostFor): int {
        $auto = max(5, intdiv($minGap, 2));
        if ($auto >= $minGap) {
            $auto = intdiv($minGap, 2);
        }
        return min($auto, $atMostFor - 1);
    }

    /**
     * The hold instant H = min(F + lockAtLeastFor, N - 1): the lease is kept
     * until then after a short run, never into the next fire.
     */
    public static function holdUntil(int $fire, int $atLeastFor, int $nextFire): int {
        return min($fire + $atLeastFor, $nextFire - 1);
    }
}
