<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling\cron;

use DateTimeImmutable;
use DateTimeZone;
use dev\winterframework\exception\code\CronError;

/**
 * A parsed cron expression (doc 05 §6.2-§6.3). next() searches wall-clock
 * times on a naive (UTC-backed) calendar, then maps each wall time to an
 * instant in the zone with explicit DST rules:
 *  R1 a wall time that exists once fires then;
 *  R2 a wall time inside a spring-forward gap fires at the transition, and
 *     every fire inside one gap coalesces into that run;
 *  R3 a wall time repeated by fall-back fires on the first pass only;
 *  R4 unless the hour field is "*" or "*\/n" (interval-like), which fires on
 *     both passes, following real time;
 *  R5 searches give up after 5 years.
 * Immutable, so one instance can be shared by coroutines.
 */
final class CronExpression {
    private const int SEARCH_YEARS = 5;

    private readonly bool $intervalLike;

    private function __construct(
        private readonly CronField $second,
        private readonly CronField $minute,
        private readonly CronField $hour,
        private readonly CronField $dom,
        private readonly CronField $month,
        private readonly CronField $dow
    ) {
        $this->intervalLike = (bool)preg_match('#^\*(/\d+)?$#', $hour->text);
    }

    /** @throws InvalidCronExpressionException */
    public static function parse(string $expression): self {
        $f = CronParser::parse($expression);
        $cron = new self($f[0], $f[1], $f[2], $f[3], $f[4], $f[5]);
        // A leap year start: every day/month combination occurs within 5 years.
        if ($cron->nextWallMatch(gmmktime(0, 0, 0, 1, 1, 2024) - 1) === null) {
            throw new InvalidCronExpressionException('Invalid cron expression: it never fires (no match within '
                . self::SEARCH_YEARS . ' years)')->withWinterErrorCode(CronError::NEVER_FIRES);
        }
        return $cron;
    }

    public static function isValid(string $expression): bool {
        try {
            self::parse($expression);
            return true;
        } catch (InvalidCronExpressionException) {
            return false;
        }
    }

    /** Normalized 6-field form, second first, names upper-cased. */
    public function getExpression(): string {
        return implode(' ', [$this->second->text, $this->minute->text, $this->hour->text,
            $this->dom->text, $this->month->text, $this->dow->text]);
    }

    /** The hour field is "*" or "*\/n": repeated fall-back hours fire on both passes (R4). */
    public function isIntervalLike(): bool {
        return $this->intervalLike;
    }

    /**
     * Static approximation of the smallest gap between fires (doc 05 §6.4):
     * the finest of second/minute/hour with more than one value decides.
     * DST can make real gaps shorter; the runtime caps the hold at the next fire.
     */
    public function minGapSeconds(): int {
        if (($s = $this->second->smallestStep(60)) > 0) {
            return $s;
        }
        if (($m = $this->minute->smallestStep(60)) > 0) {
            return $m * 60;
        }
        if (($h = $this->hour->smallestStep(24)) > 0) {
            return $h * 3600;
        }
        return 86400;
    }

    /** Next fire strictly after $after, in $zone; null when none within 5 years. */
    public function next(DateTimeImmutable $after, DateTimeZone $zone): ?DateTimeImmutable {
        $ts = $this->nextTimestamp($after->getTimestamp(), $zone);
        return $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
    }

    /** @return list<DateTimeImmutable> the next $n fires */
    public function nextN(DateTimeImmutable $after, DateTimeZone $zone, int $n): array {
        $out = [];
        $ts = $after->getTimestamp();
        for ($i = 0; $i < $n; $i++) {
            $ts = $this->nextTimestamp($ts, $zone);
            if ($ts === null) {
                break;
            }
            $out[] = (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
        }
        return $out;
    }

    /** Next fire instant (Unix seconds) strictly after $afterTs, or null. */
    public function nextTimestamp(int $afterTs, DateTimeZone $zone): ?int {
        $wall = $afterTs + self::offsetAt($zone, $afterTs);
        $best = null;
        for ($guard = 0; $guard < 4; $guard++) {
            $w = $this->nextWallMatch($wall);
            if ($w === null) {
                break;
            }
            [$valid, $gap] = self::instants($w, $zone);
            if ($gap !== null) {
                if ($gap > $afterTs) {
                    $best = $gap;
                    break;
                }
                $wall = $w;
                continue;
            }
            $candidates = $this->intervalLike ? $valid : [$valid[0]];
            foreach ($candidates as $t) {
                if ($t > $afterTs) {
                    $best = $t;
                    break 2;
                }
            }
            // $afterTs lies in the second pass of a repeated range: skip the
            // walls whose first-pass instant is not after it.
            $wall = max($w, $afterTs + ($w - $valid[0]));
        }
        if ($this->intervalLike) {
            $second = $this->secondPassCandidate($afterTs, $zone);
            if ($second !== null && ($best === null || $second < $best)) {
                $best = $second;
            }
        }
        return $best;
    }

    /**
     * R4: when $afterTs lies in the first pass of a repeated range [A, B),
     * the first wall match at or after A, resolved with the second offset.
     */
    private function secondPassCandidate(int $afterTs, DateTimeZone $zone): ?int {
        $transitions = $zone->getTransitions($afterTs, $afterTs + 86400) ?: [];
        foreach (array_slice($transitions, 1) as $tr) {
            $t = (int)$tr['ts'];
            if ($t <= $afterTs) {
                continue;
            }
            $new = (int)$tr['offset'];
            $old = self::offsetAt($zone, $t - 1);
            if ($old <= $new) {
                return null;
            }
            if ($afterTs < $t - ($old - $new)) {
                return null;
            }
            $w = $this->nextWallMatch($t + $new - 1);
            if ($w === null || $w >= $t + $old) {
                return null;
            }
            return $w - $new;
        }
        return null;
    }

    /**
     * Instants at which wall time $naive occurs in $zone, ascending, or the
     * transition instant when it falls inside a gap.
     *
     * @return array{0: list<int>, 1: ?int}
     */
    private static function instants(int $naive, DateTimeZone $zone): array {
        $offsets = array_unique([
            self::offsetAt($zone, $naive - 86400),
            self::offsetAt($zone, $naive),
            self::offsetAt($zone, $naive + 86400),
        ]);
        $valid = [];
        foreach ($offsets as $o) {
            $t = $naive - $o;
            if (self::offsetAt($zone, $t) === $o) {
                $valid[] = $t;
            }
        }
        if ($valid) {
            sort($valid);
            return [array_values(array_unique($valid)), null];
        }
        $early = $naive - max($offsets);
        $late = $naive - min($offsets);
        foreach ($zone->getTransitions($early, $late) ?: [] as $tr) {
            if ((int)$tr['ts'] > $early) {
                return [[], (int)$tr['ts']];
            }
        }
        return [[], $late];
    }

    private static function offsetAt(DateTimeZone $zone, int $ts): int {
        return $zone->getOffset(new DateTimeImmutable('@' . $ts));
    }

    /** Smallest naive wall time > $afterNaive matching every field, within 5 years. */
    private function nextWallMatch(int $afterNaive): ?int {
        [$y, $m, $d, $h, $i, $s] = array_map('intval', explode(' ', gmdate('Y n j G i s', $afterNaive + 1)));
        $limit = $y + self::SEARCH_YEARS;
        while ($y <= $limit) {
            if (!$this->month->has($m)) {
                $next = $this->month->nextFrom($m + 1);
                if ($next < 0) {
                    $y++;
                    $m = $this->month->first();
                } else {
                    $m = $next;
                }
                $d = 1;
                $h = $i = $s = 0;
                continue;
            }
            $dim = (int)gmdate('t', gmmktime(0, 0, 0, $m, 1, $y));
            if ($d > $dim) {
                if (++$m > 12) {
                    $m = 1;
                    $y++;
                }
                $d = 1;
                $h = $i = $s = 0;
                continue;
            }
            if (!$this->dayMatches($y, $m, $d, $dim)) {
                $d++;
                $h = $i = $s = 0;
                continue;
            }
            $nh = $this->hour->nextFrom($h);
            if ($nh < 0) {
                $d++;
                $h = $i = $s = 0;
                continue;
            }
            if ($nh !== $h) {
                $h = $nh;
                $i = $s = 0;
            }
            $ni = $this->minute->nextFrom($i);
            if ($ni < 0) {
                $h++;
                $i = $s = 0;
                if ($h > 23) {
                    $d++;
                    $h = 0;
                }
                continue;
            }
            if ($ni !== $i) {
                $i = $ni;
                $s = 0;
            }
            $ns = $this->second->nextFrom($s);
            if ($ns < 0) {
                $i++;
                $s = 0;
                if ($i > 59) {
                    $h++;
                    $i = 0;
                    if ($h > 23) {
                        $d++;
                        $h = 0;
                    }
                }
                continue;
            }
            return gmmktime($h, $i, $ns, $m, $d, $y);
        }
        return null;
    }

    /** POSIX/Vixie: both day fields restricted → either matches; otherwise both must. */
    private function dayMatches(int $y, int $m, int $d, int $dim): bool {
        $domMatch = $this->dom->last ? $d === $dim : $this->dom->has($d);
        $dowMatch = $this->dow->has((int)gmdate('w', gmmktime(0, 0, 0, $m, $d, $y)));
        if ($this->dom->star || $this->dow->star) {
            return $domMatch && $dowMatch;
        }
        return $domMatch || $dowMatch;
    }
}
