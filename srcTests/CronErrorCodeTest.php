<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/scheduling/SchedulingFixtures.php';

use dev\winterframework\exception\code\CronError;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\task\scheduling\cron\CronExpression;
use dev\winterframework\task\scheduling\cron\InvalidCronExpressionException;
use dev\winterframework\task\scheduling\stereotype\Scheduled;
use dev\winterframework\test\error\ErrorCodeAssert;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\TestCase;

/** Doc 05 §6.6 (README P10): every scheduling error carries a specific CRON code. */
final class CronErrorCodeTest extends TestCase {

    private static function codeOf(callable $fn): string {
        try {
            $fn();
        } catch (\Throwable $e) {
            return ErrorCodes::codeOf($e);
        }
        throw new AssertionFailed('expected an exception');
    }

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([CronError::class], ['CRON']);
        $e = new InvalidCronExpressionException('x');
        $this->assertSame('WINTER-CRON-0001', ErrorCodes::codeOf($e));
        $this->assertFalse(ErrorCodes::isUnspecific(ErrorCodes::of($e)));
        $this->assertSame('WINTER-CRON-0001', self::codeOf(fn() => CronExpression::parse('61 * * * *')));
        $src = __DIR__ . '/../src';
        $scan = ErrorCodeAssert::scanDirectory($src);
        foreach ($scan['uncoded'] as $file => $sites) {
            $this->assertFalse(str_starts_with($file, 'task/scheduling/'), $file . ': ' . implode('; ', $sites));
        }
    }

    public function testUnsupportedQuartzSyntaxIsCron0002(): void {
        foreach (['0 0 15W * *', '0 0 * * 5#3', '0 0 * * 5L', '0 0 LW * *', '0 0 L-2 * *', '@reboot'] as $expr) {
            $this->assertSame('WINTER-CRON-0002', self::codeOf(fn() => CronExpression::parse($expr)), $expr);
        }
    }

    public function testNeverFiresIsCron0003(): void {
        $this->assertSame('WINTER-CRON-0003', self::codeOf(fn() => CronExpression::parse('0 0 30 2 *')));
        $this->assertSame('WINTER-CRON-0003', self::codeOf(fn() => (new Scheduled(cron: '0 0 31 4 *'))->validate('X::y')));
    }

    public function testBootErrorsCarryCodes(): void {
        $rows = [
            ['WINTER-CRON-0004', fn() => (new Scheduled(fixedRate: 5, cron: '@daily'))->validate('X::y')],
            ['WINTER-CRON-0004', fn() => (new Scheduled(initialDelay: 5, cron: '@daily'))->validate('X::y')],
            ['WINTER-CRON-0005', fn() => (new Scheduled(cron: '@daily', zone: 'Nope/Nope'))->validate('X::y')],
            ['WINTER-CRON-0006', fn() => (new Scheduled(fixedDelay: 5, onePodOnly: true))->validate('X::y')],
            ['WINTER-CRON-0011', fn() => (new Scheduled())->setFixedRate(0)],
        ];
        foreach ($rows as $i => [$code, $fn]) {
            $this->assertSame($code, self::codeOf($fn), "row $i");
        }
        // 0007-0009 are pinned with their sites in ScheduledAttributeTest / ScheduledExecutorTest.
        $this->assertSame('Annotation #[Scheduled], both parameters \'fixedDelay\' and \'fixedRate\' cannot be set at same time X::y',
            (function () {
                try {
                    (new Scheduled(fixedDelay: 1, fixedRate: 1))->validate('X::y');
                } catch (AnnotationException $e) {
                    return $e->getMessage();
                }
                return '';
            })());
    }

    public function testNoCronCodeIsClientVisible(): void {
        foreach (CronError::cases() as $c) {
            $this->assertFalse($c->isClientVisible(), $c->value);
        }
    }
}
