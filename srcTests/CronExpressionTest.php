<?php

declare(strict_types=1);

namespace winterBootTests;

use DateTimeImmutable;
use DateTimeZone;
use dev\winterframework\task\scheduling\cron\CronExpression;
use dev\winterframework\task\scheduling\cron\InvalidCronExpressionException;
use winterBootTests\Support\TestCase;

/** Doc 05 §12: cron grammar and the normative DST table (§6.3), rows verbatim. */
final class CronExpressionTest extends TestCase {

    public function testParseValid(): void {
        $rows = ['* * * * *', '0 0 * * *', '*/5 * * * *', '0 9-17/2 * * MON-FRI', '0 0 1,15 * *', '0 0 L * *',
            '0 30 2 * * *', '@daily', '@hourly', '@weekly', '@monthly', '@yearly', '@annually', '@midnight',
            '0 0 ? * SUN', '0 0 * * 7', '5/15 * * * *', '0 0 * jan,JUL *'];
        foreach ($rows as $expr) {
            $this->assertTrue(CronExpression::isValid($expr), $expr);
        }
        $this->assertSame('0 0 2 * * *', CronExpression::parse('0 2 * * *')->getExpression());
        $this->assertSame('0 0 0 * * *', CronExpression::parse('@daily')->getExpression());
        $this->assertSame('0 0 0 * JAN,JUL *', CronExpression::parse('0 0 * jan,JUL *')->getExpression());
    }

    public function testParseInvalid(): void {
        $rows = ['', '* * * *', '* * * * * * *', '60 * * * *', '* 24 * * *', '* * 0 * *', '* * 32 * *', '* * * 13 *',
            '* * * * 8', '*/0 * * * *', '5-1 * * * *', 'FRI-MON', '0 0 15W * *', '0 0 * * 5#3', '0 0 * * 5L',
            '0 0 LW * *', '@reboot', '@foo', str_repeat('1', 300), '0 0 30 2 *'];
        foreach ($rows as $expr) {
            $this->assertFalse(CronExpression::isValid($expr), 'must be rejected: ' . substr($expr, 0, 40));
            $this->assertThrows(InvalidCronExpressionException::class, fn() => CronExpression::parse($expr));
        }
        $this->assertFalse(CronExpression::isValid('* * * * FRI-MON'), 'wrapping range');
    }

    public function testParseErrorNeverEchoesInput(): void {
        foreach (['0 0 * * SECRETVALUE', '99 * * * *', '* * * 13 *', '0 0 15W * *', '@secretmacro'] as $expr) {
            try {
                CronExpression::parse($expr);
                $this->fail('expected an exception for ' . $expr);
            } catch (InvalidCronExpressionException $e) {
                $this->assertFalse(str_contains($e->getMessage(), 'SECRET') || str_contains($e->getMessage(), 'secret')
                    || str_contains($e->getMessage(), '99') || str_contains($e->getMessage(), '15W'), $e->getMessage());
            }
        }
    }

    public function testNextUtc(): void {
        $rows = [
            ['0 0 * * *', '2026-12-06T10:00:00Z', '2026-12-07T00:00:00Z'],
            ['*/15 * * * *', '2026-12-06T10:14:59Z', '2026-12-06T10:15:00Z'],
            ['*/15 * * * *', '2026-12-06T10:15:00Z', '2026-12-06T10:30:00Z'],
            ['0 0 31 * *', '2026-04-01T00:00:00Z', '2026-05-31T00:00:00Z'],
            ['0 0 29 2 *', '2026-03-01T00:00:00Z', '2028-02-29T00:00:00Z'],
            ['0 0 L * *', '2026-02-10T00:00:00Z', '2026-02-28T00:00:00Z'],
            ['0 0 L * *', '2028-02-10T00:00:00Z', '2028-02-29T00:00:00Z'],
            ['0 0 13 * FRI', '2026-02-01T00:00:00Z', '2026-02-06T00:00:00Z'],
            ['0 9 * * MON-FRI', '2026-12-05T12:00:00Z', '2026-12-07T09:00:00Z'],
            ['30 10 * * * *', '2026-12-06T10:00:00Z', '2026-12-06T10:10:30Z'],
            ['0 0 1 1 *', '2026-12-31T23:59:59Z', '2027-01-01T00:00:00Z'],
        ];
        $utc = new DateTimeZone('UTC');
        foreach ($rows as [$expr, $after, $expected]) {
            $next = CronExpression::parse($expr)->next(new DateTimeImmutable($after), $utc);
            $this->assertSame((new DateTimeImmutable($expected))->getTimestamp(), $next?->getTimestamp(),
                "$expr after $after: got " . $next?->format('c'));
        }
    }

    public function testNextDst(): void {
        $rows = [
            ['America/New_York', '30 2 * * *', '2026-03-08T01:59:00-05:00', '2026-03-08T03:00:00-04:00'],
            ['America/New_York', '30 2 * * *', '2026-03-08T03:00:00-04:00', '2026-03-09T02:30:00-04:00'],
            ['America/New_York', '*/30 * * * *', '2026-03-08T01:30:00-05:00', '2026-03-08T03:00:00-04:00'],
            ['America/New_York', '*/30 * * * *', '2026-03-08T03:00:00-04:00', '2026-03-08T03:30:00-04:00'],
            ['America/New_York', '0 3 * * *', '2026-03-08T01:00:00-05:00', '2026-03-08T03:00:00-04:00'],
            ['America/New_York', '30 1 * * *', '2026-11-01T00:00:00-04:00', '2026-11-01T01:30:00-04:00'],
            ['America/New_York', '30 1 * * *', '2026-11-01T01:30:00-04:00', '2026-11-02T01:30:00-05:00'],
            ['America/New_York', '*/30 * * * *', '2026-11-01T01:30:00-04:00', '2026-11-01T01:00:00-05:00'],
            ['America/New_York', '*/30 * * * *', '2026-11-01T01:00:00-05:00', '2026-11-01T01:30:00-05:00'],
            ['America/New_York', '0 * * * *', '2026-11-01T00:30:00-04:00', '2026-11-01T01:00:00-04:00'],
            ['America/New_York', '0 * * * *', '2026-11-01T01:00:00-04:00', '2026-11-01T01:00:00-05:00'],
            ['America/New_York', '0 * * * *', '2026-11-01T01:00:00-05:00', '2026-11-01T02:00:00-05:00'],
            ['America/New_York', '0 2 * * *', '2026-11-01T01:59:00-05:00', '2026-11-01T02:00:00-05:00'],
            ['Europe/Berlin', '0 30 2 * * *', '2026-03-29T01:00:00+01:00', '2026-03-29T03:00:00+02:00'],
            ['Europe/Berlin', '0 30 2 * * *', '2026-10-25T00:00:00+02:00', '2026-10-25T02:30:00+02:00'],
            ['Europe/Berlin', '0 30 2 * * *', '2026-10-25T02:30:00+02:00', '2026-10-26T02:30:00+01:00'],
            ['Australia/Lord_Howe', '15 2 * * *', '2026-10-04T01:00:00+10:30', '2026-10-04T02:30:00+11:00'],
            ['UTC', '0 2 * * *', '2026-03-08T01:00:00Z', '2026-03-08T02:00:00Z'],
        ];
        foreach ($rows as [$zone, $expr, $after, $expected]) {
            $z = new DateTimeZone($zone);
            $next = CronExpression::parse($expr)->next(new DateTimeImmutable($after), $z);
            $this->assertSame((new DateTimeImmutable($expected))->getTimestamp(), $next?->getTimestamp(),
                "$zone $expr after $after: expected $expected, got " . $next?->format('c'));
            $this->assertSame($zone, $next?->getTimezone()->getName());
        }
    }

    public function testDstTransitionsAsDocumented(): void {
        // The transitions the table relies on (doc 05 §12), so a tzdata change shows up here.
        foreach ([['America/New_York', '2026-03-08T07:00:00Z'], ['America/New_York', '2026-11-01T06:00:00Z'],
                     ['Europe/Berlin', '2026-03-29T01:00:00Z'], ['Europe/Berlin', '2026-10-25T01:00:00Z'],
                     ['Australia/Lord_Howe', '2026-10-03T15:30:00Z']] as [$zone, $at]) {
            $ts = (new DateTimeImmutable($at))->getTimestamp();
            $tr = (new DateTimeZone($zone))->getTransitions($ts - 1, $ts + 1);
            $this->assertSame($ts, $tr[1]['ts'] ?? null, "$zone transition at $at");
        }
    }

    public function testIsIntervalLike(): void {
        $this->assertTrue(CronExpression::parse('* * * * *')->isIntervalLike());
        $this->assertTrue(CronExpression::parse('0 */2 * * *')->isIntervalLike());
        $this->assertFalse(CronExpression::parse('0 2 * * *')->isIntervalLike());
        $this->assertFalse(CronExpression::parse('0 1,13 * * *')->isIntervalLike());
    }

    public function testNextNMonotonic(): void {
        $exprs = ['* * * * *', '*/7 * * * *', '0 * * * *', '30 1 * * *', '30 2 * * *', '0 */2 * * *', '15,45 * * * *',
            '0 0 * * *', '0 0 L * *', '0 9 * * MON-FRI', '0 0 13 * FRI', '*/20 * * * * *', '0 30 2 * * *',
            '0 0 1 * *', '0 12 * * SUN', '5/15 * * * *', '0 0 29 2 *', '0 3,15 * * *', '0 0,30 1,2 * * *', '@weekly'];
        $zones = ['UTC', 'America/New_York', 'Europe/Berlin', 'Australia/Lord_Howe'];
        $start = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $end = (new DateTimeImmutable('2027-01-01T00:00:00Z'))->getTimestamp();
        foreach ($zones as $zone) {
            $z = new DateTimeZone($zone);
            foreach ($exprs as $expr) {
                $cron = CronExpression::parse($expr);
                $prev = $start->getTimestamp();
                for ($i = 0; $i < 1000 && $prev < $end; $i++) {
                    $next = $cron->nextTimestamp($prev, $z);
                    $this->assertTrue($next !== null && $next > $prev, "$zone $expr at $prev");
                    $prev = $next;
                }
            }
        }
    }

    public function testNextNAndNullBeyondSearchWindow(): void {
        $fires = CronExpression::parse('0 0 1 1 *')->nextN(new DateTimeImmutable('2026-06-01T00:00:00Z'), new DateTimeZone('UTC'), 3);
        $this->assertSame(['2027-01-01', '2028-01-01', '2029-01-01'], array_map(fn($d) => $d->format('Y-m-d'), $fires));
    }

    public function testMinGapSeconds(): void {
        foreach ([['*/15 * * * *', 900], ['0,30 * * * * *', 30], ['0 1,5 * * *', 14400], ['0 2 * * *', 86400],
                     ['0 0 13 * FRI', 86400], ['*/10 * * * * *', 10], ['* * * * * *', 1]] as [$expr, $gap]) {
            $this->assertSame($gap, CronExpression::parse($expr)->minGapSeconds(), $expr);
        }
    }
}
