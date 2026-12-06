<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Resilience;

use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\txn\support\AbstractPlatformTransactionManager;
use dev\winterframework\txn\stereotype\Transactional;
use dev\winterframework\txn\Transaction;
use dev\winterframework\txn\TransactionDefinition;
use dev\winterframework\txn\TransactionStatus;
use dev\winterframework\util\concurrent\LockException;
use dev\winterframework\txn\Savepoint;
use dev\winterframework\txn\support\AbstractTransactionObject;
use dev\winterframework\txn\support\AbstractTransactionStatus;

class GatewayTimeout extends \RuntimeException {
}

class GatewayDown extends GatewayTimeout {
}

class CardDeclined extends \RuntimeException {
}

final class FakeTxnObject extends AbstractTransactionObject {
    public function __construct() {
    }

    public function begin(): void {
    }

    public function commit(): void {
    }

    public function rollback(): void {
    }

    public function flush(): void {
    }

    public function getPreviousIsolationLevel(): ?int {
        return null;
    }

    public function isCommitted(): bool {
        return false;
    }

    public function isSavepointAllowed(): bool {
        return true;
    }

    public function getConnection(): ?\dev\winterframework\pdbc\Connection {
        return null;
    }

    public function createSavepoint(): Savepoint {
        return new Savepoint('sp');
    }

    public function rollbackToSavepoint(Savepoint $point): void {
    }

    public function releaseSavepoint(Savepoint $point): void {
    }
}

final class FakeTxnStatus extends AbstractTransactionStatus {
    public function __construct(FakeTxnObject $txn) {
        parent::__construct($txn, true);
    }
}

/** Counts begin/commit/rollback; can fail the first N commits. */
final class CountingTxnManager extends AbstractPlatformTransactionManager {
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $failCommits = 0;

    protected function doGetTransaction(TransactionDefinition $definition): TransactionStatus {
        $this->begins++;
        return new FakeTxnStatus(new FakeTxnObject());
    }

    protected function doCommit(TransactionStatus $status): void {
        if ($this->failCommits > 0) {
            $this->failCommits--;
            throw new \RuntimeException('commit failed');
        }
        $this->commits++;
    }

    protected function doRollback(TransactionStatus $status): void {
        $this->rollbacks++;
    }
}

/** Natively advised in RetryableNativeTest. */
class PaymentFixture {
    public int $runs = 0;
    public array $recovered = [];
    public int $failUntil = 0;
    public ?\Closure $inner = null;

    #[Retryable(maxAttempts: 4, backoffMs: 1, retryOn: [GatewayTimeout::class], noRetryOn: [CardDeclined::class],
        fallbackMethod: 'captureFallback')]
    public function capture(string $orderId, int $cents): string {
        $this->runs++;
        if ($this->runs <= $this->failUntil) {
            throw new GatewayTimeout('timeout ' . $this->runs);
        }
        return 'captured ' . $orderId;
    }

    protected function captureFallback(GatewayTimeout $e, string $orderId, int $cents): string {
        $this->recovered[] = 'timeout:' . $orderId . ':' . $cents;
        return 'pending ' . $orderId;
    }

    protected function downFallback(GatewayDown $e): string {
        $this->recovered[] = 'down';
        return 'down';
    }

    #[Retryable(maxAttempts: 2, backoffMs: 1, fallbackMethod: 'defaultFallback')]
    public function withDefault(string $sku, int $qty = 5): string {
        $this->runs++;
        throw new GatewayTimeout('t');
    }

    protected function defaultFallback(GatewayTimeout $e, string $sku, int $qty): string {
        return 'fallback ' . $sku . ' x' . $qty;
    }

    // The fallback takes GatewayDown only: a CardDeclined is rethrown.
    #[Retryable(maxAttempts: 3, backoffMs: 1, fallbackMethod: 'downFallback')]
    public function declined(): string {
        $this->runs++;
        throw new CardDeclined('declined');
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1, noRetryOn: [CardDeclined::class])]
    public function declinedByNoRetry(): string {
        $this->runs++;
        throw new CardDeclined('declined');
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1, fallbackMethod: 'downFallback')]
    public function down(): string {
        $this->runs++;
        throw new GatewayDown('down');
    }

    // Declared first, still inside the retry: one transaction per attempt.
    #[Transactional]
    #[Retryable(maxAttempts: 3, backoffMs: 1)]
    public function txnWork(): string {
        $this->runs++;
        if ($this->runs <= $this->failUntil) {
            throw new \RuntimeException('db ' . $this->runs);
        }
        return 'saved';
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1)]
    #[Transactional]
    public function txnCommitFails(): string {
        $this->runs++;
        return 'written';
    }

    #[Transactional]
    public function outer(): string {
        return ($this->inner)();
    }

    #[Transactional(propagation: Transaction::PROPAGATION_REQUIRES_NEW)]
    #[Retryable(maxAttempts: 3, backoffMs: 1)]
    public function ownTxn(): string {
        $this->runs++;
        if ($this->runs <= $this->failUntil) {
            throw new \RuntimeException('db ' . $this->runs);
        }
        return 'own';
    }

    #[Retryable(maxAttempts: 5, backoffMs: 1, retryOn: [LockException::class])]
    #[ConcurrencyLimit(limit: 1)]
    public function limited(): string {
        $this->runs++;
        if ($this->runs <= $this->failUntil) {
            throw new LockException('busy');
        }
        return 'limited ok';
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1, policy: 'payments')]
    public function viaPolicy(): string {
        $this->runs++;
        throw new \RuntimeException('policy ' . $this->runs);
    }
}

// ----------------------------------------------------------- validation fixtures

#[RestController]
class RetryOnController {
    #[Retryable]
    public function get(): string {
        return 'x';
    }
}

class RetryValidationFixture {
    #[Retryable]
    public function byRef(int &$n): void {
    }

    #[Retryable]
    public function lazy(): \Generator {
        yield 1;
    }

    #[Retryable(maxAttempts: 0)]
    public function zero(): void {
    }

    #[Retryable(retryOn: ['No\\Such\\Thing'])]
    public function unknownClass(): void {
    }
}

/** Fallback shapes for FallbackMethodResolver; the methods are never retried here. */
abstract class FallbackBase {
    protected function inherited(\Throwable $e, int $id): string {
        return 'inherited ' . $id;
    }
}

class FallbackFixture extends FallbackBase {
    public function work(int $id): string {
        return 'w';
    }

    public function nothing(): void {
    }

    public function onlyException(\RuntimeException $e): string {
        return 'only';
    }

    public function withArgs(\Throwable $e, int $id): string {
        return 'args ' . $id;
    }

    public function voidFallback(\Throwable $e): void {
    }

    private function hidden(\Throwable $e): string {
        return 'h';
    }

    public static function statik(\Throwable $e): string {
        return 's';
    }

    public function noException(int $id): string {
        return 'n';
    }

    public function exceptionLast(int $id, \Throwable $e): string {
        return 'l';
    }

    public function wrongArgType(\Throwable $e, string $id): string {
        return 'x';
    }

    public function wrongReturn(\Throwable $e): int {
        return 1;
    }

    public function unionException(\LogicException|\RuntimeException $e): string {
        return 'u';
    }

    public function many(string $mode, string ...$skus): string {
        return 'm';
    }

    public function manyOk(\Throwable $e, string $mode, string ...$skus): string {
        return $mode . ':' . implode(',', $skus);
    }

    public function manyNotVariadic(\Throwable $e, string $mode, string $sku): string {
        return 'x';
    }

    public function priced(string $sku, int $qty = 1, string $unit = 'pc'): string {
        return 'p';
    }
}

/** Scanned at startup: the named fallback does not exist. */
class MissingFallbackFixture {
    #[Retryable(fallbackMethod: 'nope')]
    public function work(int $id): string {
        return 'w';
    }
}

/** Retryable in an abstract base, fallback provided by the bean subclass. */
abstract class AbstractRetryBase {
    #[Retryable(fallbackMethod: 'later')]
    public function work(int $id): string {
        return 'w';
    }
}

class ConcreteRetryBean extends AbstractRetryBase {
    public function later(\Throwable $e, int $id): string {
        return 'later ' . $id;
    }
}

class ConcreteRetryBeanWithoutFallback extends AbstractRetryBase {
}

/** A concrete class declaring #[Retryable]: its fallback must be on it or a parent, not only on a subclass. */
class ConcreteRetryParent {
    #[Retryable(fallbackMethod: 'later')]
    public function work(int $id): string {
        return 'w';
    }
}

class ConcreteRetryChild extends ConcreteRetryParent {
    public function later(\Throwable $e, int $id): string {
        return 'later';
    }
}
