<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/aop/AroundFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\AopReentry;
use dev\winterframework\core\aop\ex\AopException;
use dev\winterframework\core\aop\NativeAopDriver;
use dev\winterframework\task\async\stereotype\Async;
use dev\winterframework\util\log\LoggerManager;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use winterBootTests\Fixtures\Aop\TAroundService;
use winterBootTests\Fixtures\Aop\TLog;
use winterBootTests\Fixtures\Aop\TRec;
use winterBootTests\Fixtures\Aop\TRetry;
use winterBootTests\Fixtures\Aop\TWrongType;
use winterBootTests\Fixtures\Aop\TWrongTypeService;
use winterBootTests\Support\NativeAdvice;
use winterBootTests\Support\TestCase;

/**
 * Around aspects re-entering natively advised methods (2.4+, design 04
 * spikes 1 and 2 as tests). Needs the winter_boot extension.
 */
final class AroundAspectNativeTest extends TestCase {

    private const ATTRS = [TRetry::class, TRec::class, TWrongType::class, Async::class];

    /** @return array{0: mixed, 1: array} */
    private function run(callable $fn, array $classes = [TAroundService::class]): array {
        TLog::$log = [];
        TLog::$beginThrows = 0;
        $handler = new TestHandler(Level::Debug);
        LoggerManager::getLogger()->pushHandler($handler);
        NativeAdvice::activate($classes, new McpTestCtx(), self::ATTRS);
        try {
            return [$fn(), $handler->getRecords()];
        } finally {
            NativeAdvice::deactivate();
            LoggerManager::getLogger()->popHandler();
        }
    }

    private static function errors(array $records): array {
        return array_values(array_filter($records, fn($r) => $r->level->value >= Level::Error->value));
    }

    public function testAroundRetriesProtectedMethod(): void {
        $svc = new TAroundService();
        [$out, $records] = $this->run(fn() => $svc->callFlaky());
        $this->assertSame('ok after 3', $out);
        $this->assertSame(3, $svc->runs);
        $this->assertSame(0, AopReentry::pendingScopes());
        $this->assertSame([], self::errors($records), 'inner attempts are not ERROR-logged');
    }

    public function testAroundProceedRunsInnerAspectsOnly(): void {
        $svc = new TAroundService();
        $this->run(fn() => $svc->callFlaky());
        $this->assertSame([
            'retry:attempt1', 'rec:begin', 'rec:failed',
            'retry:attempt2', 'rec:begin', 'rec:failed',
            'retry:attempt3', 'rec:begin', 'rec:commit',
            'retry:beginFailed:stop',
        ], TLog::$log, 'around() never re-entered; the recorder runs once per attempt');
    }

    public function testAroundRetriesPublicVoidMethod(): void {
        $svc = new TAroundService();
        [$out] = $this->run(fn() => $svc->settle(5));
        $this->assertSame(null, $out);
        $this->assertSame(2, $svc->runs);
        $this->assertSame(['retry:attempt1', 'rec:begin', 'rec:failed', 'retry:attempt2', 'rec:begin', 'rec:commit',
            'retry:beginFailed:stop'], TLog::$log, 'declared first, the order-0 recorder still runs inside');
    }

    public function testInnerLockExceptionDoesNotReachOuterAspects(): void {
        $svc = new TAroundService();
        [$out] = $this->run(function () use ($svc) {
            TLog::$beginThrows = 2;
            return $svc->lockBusy();
        });
        $this->assertSame('locked work', $out);
        $this->assertSame(1, $svc->runs);
        $outer = array_values(array_filter(TLog::$log, fn($l) => str_starts_with($l, 'outer:')));
        $this->assertSame(['outer:begin', 'outer:beginFailed:stop'], $outer);
        $this->assertSame(['rec:begin', 'rec:beginFailed:RuntimeException', 'rec:begin',
            'rec:beginFailed:RuntimeException', 'rec:begin', 'rec:commit'],
            array_values(array_filter(TLog::$log, fn($l) => str_starts_with($l, 'rec:'))));
        $this->assertSame(['retry:attempt1', 'retry:attempt2', 'retry:attempt3', 'retry:beginFailed:stop'],
            array_values(array_filter(TLog::$log, fn($l) => str_starts_with($l, 'retry:'))));
    }

    public function testInnerCacheableHitDoesNotReachOuterAspects(): void {
        $svc = new TAroundService();
        [$out] = $this->run(fn() => $svc->cached());
        $this->assertSame('cached', $out);
        $this->assertSame(0, $svc->runs);
        $this->assertSame(['outer:begin', 'retry:attempt1', 'rec:begin', 'rec:beginFailed:stop',
            'retry:beginFailed:stop', 'outer:beginFailed:stop'], TLog::$log);
    }

    public function testExhaustionNotLoggedByDriver(): void {
        $svc = new TAroundService();
        [$caught, $records] = $this->run(function () use ($svc) {
            try {
                $svc->always();
                return null;
            } catch (\DomainException $e) {
                return $e;
            }
        });
        $this->assertTrue($caught instanceof \DomainException);
        $this->assertSame(spl_object_id($svc->lastThrown), spl_object_id($caught), 'the last attempt\'s instance');
        $this->assertSame(3, $svc->runs);
        $this->assertSame([], self::errors($records));
    }

    public function testAroundExceptionPropagatesUnchanged(): void {
        $svc = new TAroundService();
        [$caught] = $this->run(function () use ($svc) {
            try {
                $svc->always();
            } catch (\Throwable $e) {
                return $e;
            }
            return null;
        });
        $this->assertSame($svc->lastThrown, $caught);
        $this->assertSame('attempt 3', $caught->getMessage());
        $this->assertSame(['retry:beginFailed:DomainException'],
            array_values(array_filter(TLog::$log, fn($l) => str_starts_with($l, 'retry:begin'))),
            'the around aspect gets one beginFailed, from the outer frame');
    }

    public function testAroundReturnVerifiedAgainstReturnType(): void {
        $svc = new TWrongTypeService();
        [$caught] = $this->run(function () use ($svc) {
            try {
                $svc->count();
            } catch (\TypeError $e) {
                return $e;
            }
            return null;
        }, [TWrongTypeService::class]);
        $this->assertTrue($caught instanceof \TypeError, 'a wrong around() result never reaches the caller');
    }

    public function testReentryTokenDoesNotEnqueueAsync(): void {
        $svc = new TAroundService();
        [$out] = $this->run(function () use ($svc) {
            // As the async worker does: one bypass for the job's own call.
            NativeAopDriver::bypassOnce(TAroundService::class, 'asyncJob');
            $svc->asyncJob();
            return $svc->runs;
        });
        $this->assertSame(2, $out, 'the retried attempt ran the body instead of enqueuing');
    }

    public function testProceedWithoutNativeAdviceFailsClosed(): void {
        $svc = new TAroundService();
        TLog::$log = [];
        $registry = NativeAdvice::activate([TAroundService::class], new McpTestCtx(), self::ATTRS);
        NativeAdvice::deactivate();
        $interceptor = $registry->get(TAroundService::class, 'settle');
        try {
            $interceptor->aspectBegin(new AopExecutionContext($svc, [1]));
            $this->assertTrue(false, 'must throw');
        } catch (AopException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'requires native interception'), $e->getMessage());
        }
        $this->assertSame(0, $svc->runs, 'never run without its inner aspects');
    }

    public function testQuietFinishLogsDebugForInnerAttempts(): void {
        $svc = new TAroundService();
        [, $records] = $this->run(fn() => $svc->callFlaky());
        $debug = array_values(array_filter($records, fn($r) => str_contains($r->message, 'AOP inner invocation failed')));
        $this->assertSame(2, count($debug));
        $this->assertSame('DEBUG', $debug[0]->level->getName());
        $this->assertFalse(str_contains($debug[0]->message, 'transient'), 'class only, never the message');
    }

    public function testNestedAroundAspects(): void {
        $svc = new TAroundService();
        [$out] = $this->run(fn() => $svc->nested());
        $this->assertSame('nested ok 4', $out);
        $this->assertSame(['outerRetry:attempt1', 'innerRetry:attempt1', 'innerRetry:attempt2',
            'outerRetry:attempt2', 'innerRetry:attempt1', 'innerRetry:attempt2'],
            array_values(array_filter(TLog::$log, fn($l) => str_contains($l, ':attempt'))));
        $this->assertSame(0, AopReentry::pendingScopes());
    }

    public function testRecursiveCallRunsFullPipeline(): void {
        $svc = new TAroundService();
        [$out] = $this->run(fn() => $svc->recurse(2));
        $this->assertSame(2, $out);
        $this->assertSame(['retry:attempt1', 'retry:attempt1', 'retry:attempt1'],
            array_values(array_filter(TLog::$log, fn($l) => str_contains($l, ':attempt'))),
            'a recursive call from the body is a new outer call, not a re-entry');
    }
}
