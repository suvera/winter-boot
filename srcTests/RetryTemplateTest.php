<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/RetryFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\reflection\ClassResources;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\resilience\retry\RetryException;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\util\log\LoggerManager;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use winterBootTests\Fixtures\Resilience\DiscoveredRetryListener;
use winterBootTests\Fixtures\Resilience\RecordingRetryListener;
use winterBootTests\Fixtures\Resilience\ThrowingRetryListener;
use winterBootTests\Fixtures\Resilience\UndeclaredRetryListener;
use winterBootTests\Support\TestCase;

/** Design 04 §5.4: RetryTemplate and the shared RetryExecutor loop. */
final class RetryTemplateTest extends TestCase {

    /** @var int[] */
    private array $sleeps = [];

    private function template(?RetryPolicy $p = null, RecordingRetryListener ...$l): RetryTemplate {
        RetryExecutor::resetStatics();
        $this->sleeps = [];
        $t = RetryTemplate::create($p ?? RetryPolicy::builder()->maxAttempts(3)->backoff(100, 2.0, 1000, 0.0)->build(), ...$l);
        $t->setExecutor(new RetryExecutor(function (int $ms) {
            $this->sleeps[] = $ms;
        }));
        return $t;
    }

    private static function flaky(int $failures, ?\Throwable &$last = null): \Closure {
        $n = 0;
        return function () use (&$n, $failures, &$last) {
            if (++$n <= $failures) {
                throw $last = new \RuntimeException('transient ' . $n);
            }
            return 'ok ' . $n;
        };
    }

    private function captureLogs(callable $fn): array {
        $handler = new TestHandler(Level::Debug);
        LoggerManager::getLogger()->pushHandler($handler);
        try {
            $out = $fn();
        } finally {
            LoggerManager::getLogger()->popHandler();
        }
        return [$out, $handler->getRecords()];
    }

    public function testReturnsAfterTransientFailures(): void {
        $this->assertSame('ok 3', $this->template()->execute(self::flaky(2)));
        $this->assertSame([100, 200], $this->sleeps);
    }

    public function testRethrowsLastFailureUnchanged(): void {
        $last = null;
        try {
            $this->template()->execute(self::flaky(5, $last));
            $this->assertTrue(false, 'must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame($last, $e);
            $this->assertSame('transient 3', $e->getMessage());
        }
    }

    public function testWrapFailuresProducesRetryException(): void {
        $last = null;
        try {
            $this->template()->execute(self::flaky(5, $last), null, 'wrapped', true);
            $this->assertTrue(false, 'must throw');
        } catch (RetryException $e) {
            $this->assertSame(3, $e->getAttempts());
            $this->assertSame(3, count($e->getFailures()));
            $this->assertSame($last, $e->getPrevious());
            $this->assertFalse(str_contains($e->getMessage(), 'transient'), 'no failure message in it');
        }
    }

    public function testListenerCallbacks(): void {
        $l = new RecordingRetryListener();
        $this->template(null, $l)->execute(self::flaky(1), null, 'charge');
        $this->assertSame(['retry:charge:1:RuntimeException:100', 'success:2'], $l->events);
        $l->events = [];
        try {
            $this->template(null, $l)->execute(self::flaky(9));
        } catch (\RuntimeException) {
        }
        $this->assertSame('exhausted:3:RuntimeException', $l->events[2]);
    }

    public function testSleepsUseInjectedSleeper(): void {
        $start = hrtime(true);
        $this->template(RetryPolicy::builder()->maxAttempts(3)->fixedBackoff(5000)->build())->execute(self::flaky(2));
        $this->assertSame([5000, 5000], $this->sleeps);
        $this->assertTrue(hrtime(true) - $start < 1_000_000_000, 'did not really sleep');
    }

    public function testLogsNeverCarryMessages(): void {
        [, $records] = $this->captureLogs(function () {
            try {
                $this->template()->execute(function () {
                    throw new \RuntimeException('secret-token-123');
                }, null, 'svc');
            } catch (\RuntimeException) {
            }
        });
        $warn = array_values(array_filter($records, fn($r) => $r->level === Level::Warning));
        $this->assertSame(3, count($warn), 'two retry lines and one exhausted line');
        $this->assertTrue(str_ends_with($warn[0]->message, "Retry 'svc' attempt 1/3 failed with RuntimeException; retrying in 100 ms"), $warn[0]->message);
        $this->assertTrue(str_contains($warn[2]->message, "Retry 'svc' exhausted after 3 attempts ("), $warn[2]->message);
        foreach ($records as $r) {
            if ($r->level !== Level::Debug) {
                $this->assertFalse(str_contains($r->message, 'secret-token'), $r->message);
            }
        }
    }

    public function testMetricNamesCappedAt256(): void {
        RetryExecutor::resetStatics();
        RetryExecutor::pinMetricName('pinned');
        [$labels, $records] = $this->captureLogs(function () {
            $out = [];
            for ($i = 1; $i <= 300; $i++) {
                $out[$i] = RetryExecutor::metricLabel('dyn-' . $i);
            }
            $out['pinned'] = RetryExecutor::metricLabel('pinned');
            return $out;
        });
        $this->assertSame('dyn-256', $labels[256]);
        $this->assertSame('other', $labels[257]);
        $this->assertSame('other', $labels[300]);
        $this->assertSame('dyn-1', RetryExecutor::metricLabel('dyn-1'), 'known names keep their label');
        $this->assertSame('pinned', $labels['pinned'], 'boot-time names are always kept');
        $warns = array_filter($records, fn($r) => str_contains($r->message, 'counted as "other"'));
        $this->assertSame(1, count($warns));
        RetryExecutor::resetStatics();
    }

    public function testStoppingFlagEndsRetryBeforeSleep(): void {
        $this->sleeps = [];
        $n = 0;
        $recovered = null;
        $exec = new RetryExecutor(function (int $ms) {
            $this->sleeps[] = $ms;
        });
        $out = $exec->run('stop', RetryPolicy::builder()->maxAttempts(5)->build(), function () use (&$n) {
            $n++;
            RetryExecutor::markStopping();
            throw new \RuntimeException('x');
        }, function (\Throwable $e) use (&$recovered) {
            return ['fallback', function () use ($e, &$recovered) {
                $recovered = $e;
                return 'recovered';
            }];
        });
        RetryExecutor::resetStatics();
        $this->assertSame('recovered', $out);
        $this->assertSame(1, $n);
        $this->assertSame([], $this->sleeps, 'no sleep once the worker is stopping');
        $this->assertTrue($recovered instanceof \RuntimeException);
    }

    public function testListenersDiscoveredFromResources(): void {
        $scanner = ClassResourceScanner::getDefaultScanner();
        $resources = ClassResources::ofValues(
            $scanner->scanDefaultClass(DiscoveredRetryListener::class),
            $scanner->scanDefaultClass(ThrowingRetryListener::class),
            $scanner->scanDefaultClass(UndeclaredRetryListener::class),
        );
        $discovered = new DiscoveredRetryListener();
        $ctx = new McpTestCtx([
            DiscoveredRetryListener::class => $discovered,
            ThrowingRetryListener::class => new ThrowingRetryListener(),
        ]);
        $reg = new RetryPolicyRegistry();
        $reg->configure($resources, new McpTestProps(), $ctx);
        $this->assertSame([DiscoveredRetryListener::class, ThrowingRetryListener::class], $reg->getListenerClasses());

        $exec = new RetryExecutor(fn(int $ms) => null);
        [$out, $records] = $this->captureLogs(fn() => $exec->run('disc', RetryPolicy::builder()->build(),
            self::flaky(1), null, $reg->listeners()));
        $this->assertSame('ok 2', $out, 'a throwing listener does not change the outcome');
        $this->assertSame(['retry:disc:1:RuntimeException:' . explode(':', $discovered->events[0])[4], 'success:2'], $discovered->events);
        $this->assertSame(2, count(array_filter($records, fn($r) => str_contains($r->message, 'ThrowingRetryListener failed'))));
    }

    public function testKillSwitchRunsOnce(): void {
        $reg = new RetryPolicyRegistry();
        $reg->configure(ClassResources::ofValues(), new McpTestProps(['winter.resilience.retry.enabled' => false]));
        $ctx = new McpTestCtx([RetryPolicyRegistry::class => $reg]);
        $t = new RetryTemplate();
        (new \ReflectionProperty(RetryTemplate::class, 'appCtx'))->setValue($t, $ctx);
        $t->setExecutor(new RetryExecutor(fn(int $ms) => null));
        try {
            $t->execute(self::flaky(1));
            $this->assertTrue(false, 'one attempt only');
        } catch (\RuntimeException $e) {
            $this->assertSame('transient 1', $e->getMessage());
        }
    }
}
