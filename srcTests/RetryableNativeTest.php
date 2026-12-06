<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/resilience/RetryableFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\reflection\ClassResources;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiterRegistry;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\txn\PlatformTransactionManager;
use dev\winterframework\txn\stereotype\Transactional;
use dev\winterframework\util\log\LoggerManager;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use winterBootTests\Fixtures\Resilience\CardDeclined;
use winterBootTests\Fixtures\Resilience\CountingTxnManager;
use winterBootTests\Fixtures\Resilience\GatewayDown;
use winterBootTests\Fixtures\Resilience\GatewayTimeout;
use winterBootTests\Fixtures\Resilience\PaymentFixture;
use winterBootTests\Support\NativeAdvice;
use winterBootTests\Support\TestCase;

/**
 * #[Retryable(fallbackMethod: ...)] + #[Transactional] through the winter_boot
 * extension (design 04 §6.3, RetryTransactionalTest cases included).
 */
final class RetryableNativeTest extends TestCase {

    public const ATTRS = [Retryable::class, ConcurrencyLimit::class, Transactional::class];

    private CountingTxnManager $txn;

    /** @return array{0: mixed, 1: array} */
    private function run(callable $fn, array $props = []): array {
        RetryExecutor::resetStatics();
        RetryPolicyRegistry::resetFallback();
        ConcurrencyLimiterRegistry::resetFallback();
        $this->txn = new CountingTxnManager();
        $reg = new RetryPolicyRegistry();
        $ctx = new McpTestCtx([
            PlatformTransactionManager::class => $this->txn,
            RetryPolicyRegistry::class => $reg,
        ]);
        $reg->configure(ClassResources::ofValues(), new McpTestProps($props), $ctx);
        $handler = new TestHandler(Level::Debug);
        LoggerManager::getLogger()->pushHandler($handler);
        NativeAdvice::activate([PaymentFixture::class], $ctx, self::ATTRS);
        try {
            return [$fn(), $handler->getRecords()];
        } finally {
            NativeAdvice::deactivate();
            LoggerManager::getLogger()->popHandler();
            RetryPolicyRegistry::resetFallback();
            ConcurrencyLimiterRegistry::resetFallback();
        }
    }

    private static function catching(callable $fn): mixed {
        try {
            return $fn();
        } catch (\Throwable $t) {
            return $t;
        }
    }

    public function testRetriesUntilSuccess(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 2;
        [$out, $records] = $this->run(fn() => $svc->capture('o-1', 500));
        $this->assertSame('captured o-1', $out);
        $this->assertSame(3, $svc->runs);
        $this->assertSame([], $svc->recovered);
        $warn = array_values(array_filter($records, fn($r) => $r->level === Level::Warning));
        $this->assertSame(2, count($warn));
        $this->assertTrue(str_contains($warn[0]->message, "Retry '" . PaymentFixture::class
            . "::capture' attempt 1/4 failed with " . GatewayTimeout::class), $warn[0]->message);
        $this->assertSame([], array_filter($records, fn($r) => $r->level->value >= Level::Error->value));
    }

    public function testFallbackReceivesExceptionAndArgs(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 99;
        [$out, $records] = $this->run(fn() => $svc->capture('o-2', 700));
        $this->assertSame('pending o-2', $out);
        $this->assertSame(4, $svc->runs);
        $this->assertSame(['timeout:o-2:700'], $svc->recovered);
        $exhausted = array_values(array_filter($records, fn($r) => str_contains($r->message, 'exhausted after 4 attempts')));
        $this->assertSame(1, count($exhausted));
        $this->assertTrue(str_ends_with($exhausted[0]->message, 'recovered by captureFallback'), $exhausted[0]->message);
    }

    public function testFallbackGetsDefaultedArgumentTheCallerLeftOut(): void {
        $svc = new PaymentFixture();
        [$out] = $this->run(fn() => self::catching(fn() => $svc->withDefault('sku-1')));
        $this->assertSame('fallback sku-1 x5', $out);
    }

    public function testFallbackWithExceptionOnly(): void {
        $svc = new PaymentFixture();
        [$out] = $this->run(fn() => $svc->down());
        $this->assertSame('down', $out);
        $this->assertSame(3, $svc->runs);
        $this->assertSame(['down'], $svc->recovered);
    }

    public function testNotRetryableNeitherRetriedNorFallenBack(): void {
        $svc = new PaymentFixture();
        [$out] = $this->run(fn() => self::catching(fn() => $svc->declinedByNoRetry()));
        $this->assertTrue($out instanceof CardDeclined);
        $this->assertSame(1, $svc->runs);
        $svc2 = new PaymentFixture();
        [$out2] = $this->run(fn() => self::catching(fn() => $svc2->declined()));
        $this->assertTrue($out2 instanceof CardDeclined, 'the GatewayDown fallback does not take a CardDeclined');
        $this->assertSame([], $svc2->recovered);
        $this->assertSame(3, $svc2->runs);
    }

    public function testKillSwitchRunsOnce(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 1;
        [$out] = $this->run(fn() => self::catching(fn() => $svc->capture('o', 1)),
            ['winter.resilience.retry.enabled' => false]);
        $this->assertTrue($out instanceof GatewayTimeout);
        $this->assertSame(1, $svc->runs);
        $this->assertSame([], $svc->recovered, 'no fallback when retries are off');
    }

    public function testNamedPolicyAppliesAtRuntime(): void {
        $svc = new PaymentFixture();
        [$out] = $this->run(fn() => self::catching(fn() => $svc->viaPolicy()),
            ['winter.resilience.retry.policies.payments.maxBackoffMs' => 1]);
        $this->assertTrue($out instanceof \RuntimeException);
        $this->assertSame(3, $svc->runs, 'the attribute maxAttempts wins');
    }

    // ------------------------------------------------ RetryTransactionalTest (§12)

    public function testEachAttemptGetsOwnTransaction(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 2;
        [$out] = $this->run(fn() => $svc->txnWork());
        $this->assertSame('saved', $out);
        $this->assertSame([3, 1, 2], [$this->txn->begins, $this->txn->commits, $this->txn->rollbacks],
            'Transactional declared first still runs inside the retry');
    }

    public function testCommitFailureIsRetried(): void {
        $svc = new PaymentFixture();
        [$out] = $this->run(function () use ($svc) {
            $this->txn->failCommits = 1;
            return $svc->txnCommitFails();
        });
        $this->assertSame('written', $out);
        $this->assertSame(2, $svc->runs);
        $this->assertSame(1, $this->txn->commits);
    }

    public function testRetryDisabledInsideOuterTransaction(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 1;
        $svc->inner = fn() => $svc->txnWork();
        [$out, $records] = $this->run(fn() => self::catching(fn() => $svc->outer()));
        $this->assertTrue($out instanceof \RuntimeException);
        $this->assertSame(1, $svc->runs, 'one attempt inside an outer transaction');
        $skip = array_filter($records, fn($r) => str_contains($r->message, 'skipped: called inside an existing transaction'));
        $this->assertSame(1, count($skip));

        $svc2 = new PaymentFixture();
        $svc2->failUntil = 1;
        $svc2->inner = fn() => $svc2->ownTxn();
        [$out2] = $this->run(fn() => $svc2->outer());
        $this->assertSame('own', $out2, 'REQUIRES_NEW keeps retrying');
        $this->assertSame(2, $svc2->runs);
    }

    public function testEachAttemptTakesFreshPermit(): void {
        $svc = new PaymentFixture();
        $svc->failUntil = 2;
        [[$out, $limiter]] = $this->run(fn() => [$svc->limited(),
            ConcurrencyLimiterRegistry::of(null)->all()[PaymentFixture::class . '::limited'] ?? null]);
        $this->assertSame('limited ok', $out, 'limit 1 does not block the next attempt');
        $this->assertSame(3, $svc->runs);
        $this->assertTrue($limiter !== null);
        $this->assertSame(0, $limiter->inUse());
        $this->assertSame(0, $limiter->holderCount());
    }
}
