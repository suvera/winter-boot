<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\txn\PlatformTransactionManager;
use dev\winterframework\txn\support\AbstractPlatformTransactionManager;
use dev\winterframework\txn\Transaction;
use dev\winterframework\txn\stereotype\Transactional;
use Throwable;

/**
 * Read-only "outer transaction" check of #[Retryable] (2.4+): a method
 * that joins an already active transaction (#[Transactional] with
 * REQUIRED, SUPPORTS or MANDATORY) cannot be retried, because its first
 * failure marked the shared transaction rollback-only.
 */
final class RetryTxnGuard {

    public static function isActiveFor(AopContext $ctx): bool {
        $attrs = $ctx->getMethod()->getAttributes(Transactional::class);
        if ($attrs === []) {
            return false;
        }
        /** @var Transactional $txn */
        $txn = $attrs[0]->newInstance();
        if (!in_array($txn->propagation, [
            Transaction::PROPAGATION_REQUIRED,
            Transaction::PROPAGATION_SUPPORTS,
            Transaction::PROPAGATION_MANDATORY,
        ], true)) {
            return false;
        }
        $mgr = self::manager($ctx->getApplicationContext(), $txn);
        return $mgr instanceof AbstractPlatformTransactionManager && $mgr->isTransactionActive();
    }

    private static function manager(ApplicationContext $appCtx, Transactional $txn): ?PlatformTransactionManager {
        try {
            $mgr = (empty($txn->transactionManager) || $txn->transactionManager === 'default')
                ? $appCtx->beanByClass(PlatformTransactionManager::class)
                : $appCtx->beanByName($txn->transactionManager);
        } catch (Throwable) {
            return null;
        }
        return $mgr instanceof PlatformTransactionManager ? $mgr : null;
    }
}
