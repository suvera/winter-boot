<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Resilience;

use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\resilience\stereotype\Recover;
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

    #[Retryable(maxAttempts: 4, backoffMs: 1, retryOn: [GatewayTimeout::class], noRetryOn: [CardDeclined::class])]
    public function capture(string $orderId, int $cents): string {
        $this->runs++;
        if ($this->runs <= $this->failUntil) {
            throw new GatewayTimeout('timeout ' . $this->runs);
        }
        return 'captured ' . $orderId;
    }

    #[Recover]
    protected function captureFallback(GatewayTimeout $e, string $orderId, int $cents): string {
        $this->recovered[] = 'timeout:' . $orderId . ':' . $cents;
        return 'pending ' . $orderId;
    }

    #[Recover]
    protected function downFallback(GatewayDown $e): string {
        $this->recovered[] = 'down';
        return 'down';
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1)]
    public function declined(): string {
        $this->runs++;
        throw new CardDeclined('declined');
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1, noRetryOn: [CardDeclined::class])]
    public function declinedByNoRetry(): string {
        $this->runs++;
        throw new CardDeclined('declined');
    }

    #[Retryable(maxAttempts: 3, backoffMs: 1)]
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

class AmbiguousRecoverFixture {
    #[Retryable]
    public function work(int $id): string {
        return 'w';
    }

    #[Recover]
    public function a(\RuntimeException $e): string {
        return 'a';
    }

    #[Recover]
    public function b(\RuntimeException $e, int $id): string {
        return 'b';
    }
}

class RecoverMatchFixture {
    #[Retryable]
    public function work(int $id): string {
        return 'w';
    }

    #[Retryable(recover: 'explicitOne')]
    public function explicit(int $id): string {
        return 'w';
    }

    #[Retryable(recover: 'notMarked')]
    public function explicitUnmarked(): string {
        return 'w';
    }

    #[Retryable]
    public function nothing(): void {
    }

    #[Recover]
    public function generic(\Exception $e): string {
        return 'generic';
    }

    #[Recover]
    public function specific(\RuntimeException $e, int $id): string {
        return 'specific ' . $id;
    }

    #[Recover]
    public function wrongArgs(\LogicException $e, string $id): string {
        return 'never';
    }

    #[Recover]
    public function wrongReturn(\DomainException $e): int {
        return 0;
    }

    #[Recover]
    public function explicitOne(\Throwable $e, int $id): string {
        return 'explicit';
    }

    public function notMarked(\Throwable $e): string {
        return 'x';
    }
}
