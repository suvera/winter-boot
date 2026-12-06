<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/scheduling/SchedulingFixtures.php';

use dev\winterframework\core\app\WinterWebSwooleApplication;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\task\scheduling\FireGrid;
use dev\winterframework\task\scheduling\MissedRun;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\util\concurrent\DefaultLockManager;
use winterBootTests\Fixtures\Scheduling\CronJobs;
use winterBootTests\Fixtures\Scheduling\MapProps;
use winterBootTests\Fixtures\Scheduling\SchedTestCtx;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 05 §6.1: #[Scheduled] validation, defaults and the two pre-2.4 bugs. */
final class ScheduledAttributeTest extends TestCase {

    private static function def(Scheduled $s, ?SchedulingDefaults $d = null): ?ScheduledTaskDefinition {
        return ScheduledTaskDefinition::fromAttribute(1, $s, CronJobs::class, 'nightly', $d ?? new SchedulingDefaults(lockManager: 'dbLockManager'));
    }

    /** @return CronError the code of the AnnotationException $fn throws */
    private function codeOf(callable $fn): CronError {
        try {
            $fn();
        } catch (AnnotationException $e) {
            $code = $e->getWinterErrorCode();
            $this->assertTrue($code instanceof CronError, 'a CronError code');
            return $code;
        }
        throw new AssertionFailed('expected an AnnotationException');
    }

    public function testCronAccepted(): void {
        $d = self::def(new Scheduled(cron: '0 2 * * *', zone: 'Europe/Berlin'));
        $this->assertSame(ScheduledTaskDefinition::KIND_CRON, $d->kind);
        $this->assertSame('0 0 2 * * *', $d->cron->getExpression());
        $this->assertSame('Europe/Berlin', $d->zone->getName());
        $this->assertSame(CronJobs::class . '::nightly', $d->name);
        $this->assertSame('UTC', self::def(new Scheduled(cron: '@daily'), new SchedulingDefaults(zone: 'UTC'))->zone->getName());
    }

    public function testCronAndFixedRateRejected(): void {
        $this->assertSame(CronError::INVALID_TRIGGER, $this->codeOf(fn() => (new Scheduled(fixedRate: 5, cron: '* * * * *'))->validate('x')));
        $this->assertSame(CronError::INVALID_TRIGGER, $this->codeOf(fn() => (new Scheduled())->validate('x')));
    }

    public function testCronWithInitialDelayRejected(): void {
        $this->assertSame(CronError::INVALID_TRIGGER, $this->codeOf(fn() => (new Scheduled(initialDelay: 5, cron: '* * * * *'))->validate('x')));
    }

    public function testZoneWithoutCronRejected(): void {
        $this->assertSame(CronError::INVALID_ZONE, $this->codeOf(fn() => (new Scheduled(fixedRate: 5, zone: 'UTC'))->validate('x')));
    }

    public function testInvalidZoneRejected(): void {
        foreach (['Mars/Base', '+02:00', 'europe/nowhere'] as $zone) {
            $this->assertSame(CronError::INVALID_ZONE, $this->codeOf(fn() => (new Scheduled(cron: '@daily', zone: $zone))->validate('x')));
        }
        $this->assertSame(CronError::INVALID_ZONE, $this->codeOf(fn() => SchedulingDefaults::fromProperties(
            new MapProps(['winter.task.scheduling.zone' => 'Nope/Nope']))));
    }

    public function testInvalidCronCarriesItsCode(): void {
        $this->assertSame(CronError::INVALID_EXPRESSION, $this->codeOf(fn() => (new Scheduled(cron: '61 * * * *'))->validate('x')));
        $this->assertSame(CronError::UNSUPPORTED_SYNTAX, $this->codeOf(fn() => (new Scheduled(cron: '0 0 * * 5#3'))->validate('x')));
        $this->assertSame(CronError::NEVER_FIRES, $this->codeOf(fn() => (new Scheduled(cron: '0 0 30 2 *'))->validate('x')));
    }

    public function testDashDisablesTask(): void {
        $this->assertNull(self::def(new Scheduled(cron: '-')));
        $s = new Scheduled(cron: '${jobs.cron}');
        $s->setPropertyValues(new MapProps(['jobs.cron' => '-']));
        $this->assertNull(self::def($s));
    }

    public function testPlaceholderResolved(): void {
        $s = new Scheduled(cron: '${jobs.report.cron}', zone: '${jobs.zone}', missedRun: MissedRun::RUN_ONCE);
        $s->validate('x');   // placeholders are not parsed before resolution
        $s->setPropertyValues(new MapProps(['jobs.report.cron' => '30 9 * * MON-FRI', 'jobs.zone' => 'America/New_York']));
        $d = self::def($s);
        $this->assertSame('0 30 9 * * MON-FRI', $d->cron->getExpression());
        $this->assertSame('America/New_York', $d->zone->getName());
        $this->assertSame(MissedRun::RUN_ONCE, $d->missedRun);

        $bad = new Scheduled(cron: '${jobs.cron}');
        $bad->setPropertyValues(new MapProps(['jobs.cron' => 'SECRET * * * *']));
        try {
            self::def($bad);
            throw new AssertionFailed('expected an AnnotationException');
        } catch (AnnotationException $e) {
            $this->assertFalse(str_contains($e->getMessage(), 'SECRET'), 'the resolved value is never echoed');
            $this->assertSame(CronError::INVALID_EXPRESSION, $e->getWinterErrorCode());
        }
    }

    public function testStringTimingsResolveThroughDefinition(): void {
        // Resolution copies each "...String" value into its int twin; the definition must accept that.
        $props = new MapProps(['d' => 45, 'r' => 30, 'i' => 5]);
        $s = new Scheduled(fixedDelayString: '${d}', initialDelayString: '${i}');
        $s->validate('x');
        $s->setPropertyValues($props);
        $d = self::def($s);
        $this->assertSame([ScheduledTaskDefinition::KIND_FIXED_DELAY, 45, 5], [$d->kind, $d->fixedDelay, $d->initialDelay]);
        $s = new Scheduled(fixedRateString: '${r}', onePodOnly: true);
        $s->setPropertyValues($props);
        $d = self::def($s);
        $this->assertSame([ScheduledTaskDefinition::KIND_FIXED_RATE, 30, true], [$d->kind, $d->fixedRate, $d->onePodOnly]);
        $s = new Scheduled(fixedRateString: '${r}');
        $s->setPropertyValues($props);
        $this->assertSame(30, self::def($s)->fixedRate);
    }

    public function testEmptyCronPlaceholderRejected(): void {
        $this->assertSame(CronError::INVALID_EXPRESSION, $this->codeOf(fn() => (new Scheduled(cron: '${c}'))->setPropertyValues(new MapProps(['c' => '  ']))));
    }

    public function testOnePodOnlyRequiresPositiveAtMostFor(): void {
        foreach ([1, 2] as $atMost) {
            $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '@hourly', onePodOnly: true, lockAtMostFor: $atMost))));
        }
        $this->assertSame(3, self::def(new Scheduled(cron: '@hourly', onePodOnly: true, lockAtMostFor: 3))->lockAtMostFor);
        $this->assertSame(600, self::def(new Scheduled(cron: '@hourly', onePodOnly: true))->lockAtMostFor, 'lock.atMostFor default');
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '@hourly', onePodOnly: true), new SchedulingDefaults())), 'no lock manager');
    }

    public function testAtLeastMustBeBelowAtMost(): void {
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '@hourly', onePodOnly: true, lockAtMostFor: 60, lockAtLeastFor: 60))));
        $this->assertSame(59, self::def(new Scheduled(cron: '@hourly', onePodOnly: true, lockAtMostFor: 60, lockAtLeastFor: 59))->lockAtLeastFor);
    }

    public function testOnePodOnlyFixedDelayRejected(): void {
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => (new Scheduled(fixedDelay: 10, onePodOnly: true))->validate('x')));
        $this->assertSame(ScheduledTaskDefinition::KIND_FIXED_RATE, self::def(new Scheduled(fixedRate: 60, onePodOnly: true))->kind);
    }

    public function testOnePodOnlyMinGapBelowTwoRejected(): void {
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '* * * * * *', onePodOnly: true))));
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(fixedRate: 1, onePodOnly: true))));
        $this->assertSame(1, self::def(new Scheduled(cron: '*/2 * * * * *', onePodOnly: true))->lockAtLeastFor);
    }

    public function testAtLeastForMustBeBelowMinGap(): void {
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true, lockAtLeastFor: 10))));
        $this->assertSame(9, self::def(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true, lockAtLeastFor: 9))->lockAtLeastFor);
        $this->assertSame(0, self::def(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true, lockAtLeastFor: 0))->lockAtLeastFor, '0 accepted with a WARN');
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => self::def(new Scheduled(cron: '*/10 * * * * *', onePodOnly: true),
            new SchedulingDefaults(lockManager: 'm', lockAtLeastFor: 10))), 'lock.atLeastFor is checked too');
    }

    public function testLockName(): void {
        $d = self::def(new Scheduled(cron: '@daily', onePodOnly: true));
        $this->assertSame('scheduled:winterBootTests.Fixtures.Scheduling.CronJobs::nightly', $d->lockName);
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => (new Scheduled(cron: '@daily', onePodOnly: true, lockName: 'bad name'))->validate('x')));
        $this->assertSame(CronError::INVALID_ONE_POD_ONLY, $this->codeOf(fn() => (new Scheduled(cron: '@daily', onePodOnly: true, lockName: str_repeat('a', 192)))->validate('x')));
        $this->assertSame('custom:job', self::def(new Scheduled(cron: '@daily', onePodOnly: true, lockName: 'custom:job'))->lockName);
    }

    public function testMinGapSeconds(): void {
        foreach ([['*/15 * * * *', 900], ['0,30 * * * * *', 30], ['0 1,5 * * *', 14400], ['0 2 * * *', 86400], ['0 0 13 * FRI', 86400]] as [$cron, $gap]) {
            $this->assertSame($gap, FireGrid::minGapSeconds(self::def(new Scheduled(cron: $cron))), $cron);
        }
        $this->assertSame(60, FireGrid::minGapSeconds(self::def(new Scheduled(fixedRate: 60))));
    }

    public function testAutoAtLeastFor(): void {
        foreach ([[2, 600, 1], [5, 600, 2], [6, 600, 5], [60, 600, 30], [86400, 600, 599], [86400, 3, 2]] as [$gap, $atMost, $want]) {
            $this->assertSame($want, FireGrid::autoAtLeastFor($gap, $atMost), "($gap, $atMost)");
        }
    }

    public function testUnknownLockManagerFailsInMaster(): void {
        $spy = new SchedTestCtx([], ['dbLockManager' => new DefaultLockManager()]);
        $typo = self::def(new Scheduled(cron: '@daily', onePodOnly: true, lockManager: 'dbLockManger'));
        try {
            WinterWebSwooleApplication::assertLockManagerDefined($spy, $typo);
            throw new AssertionFailed('expected an AnnotationException');
        } catch (AnnotationException $e) {
            $this->assertSame(CronError::LOCK_MANAGER_NOT_BEAN, $e->getWinterErrorCode());
            $this->assertTrue(str_contains($e->getMessage(), "'dbLockManger' is not a bean"), $e->getMessage());
        }
        WinterWebSwooleApplication::assertLockManagerDefined($spy, self::def(new Scheduled(cron: '@daily', onePodOnly: true)));
        $this->assertSame(['dbLockManger', 'dbLockManager'], $spy->asked);
        $this->assertSame(0, $spy->instantiated, 'a definition lookup only');
    }

    public function testMessageQuotingFixed(): void {
        try {
            (new Scheduled())->validate('X::y');
            throw new AssertionFailed('expected an AnnotationException');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), '#[Scheduled]'), $e->getMessage());
            $this->assertFalse(str_contains($e->getMessage(), '$stereoName'), $e->getMessage());
        }
    }

    public function testFixedDelayStringWithFixedRateStringRejected(): void {
        try {
            (new Scheduled(fixedDelayString: '${a}', fixedRateString: '${b}'))->validate('X::y');
            throw new AssertionFailed('the :128 string > 0 comparison let this through before 2.4');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), "'fixedRateString' and 'fixedDelayString'"), $e->getMessage());
            $this->assertSame(CronError::INVALID_TRIGGER, $e->getWinterErrorCode());
        }
    }

    public function testInitStillAcceptsFixedTimings(): void {
        (new Scheduled(fixedDelay: 20, initialDelay: 10))->init(RefMethod::getInstance(new \ReflectionMethod(CronJobs::class, 'nightly')));
        (new Scheduled(cron: '@daily', zone: 'UTC', onePodOnly: true))->init(RefMethod::getInstance(new \ReflectionMethod(CronJobs::class, 'nightly')));
        $this->assertTrue(true);
    }
}
