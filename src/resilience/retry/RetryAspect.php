<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\AopInvocation;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AroundAspect;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * #[Retryable] (2.4+): runs the inner pipeline (every aspect ordered after
 * -500, then the body) once per attempt through AopInvocation::proceed().
 * Stateless: one instance serves every method and coroutine.
 */
final class RetryAspect implements AroundAspect {
    use Wlf4p;

    /** @var array<string, true> methods warned about an outer transaction (per worker, code-bounded) */
    private array $txnWarned = [];

    public function around(AopContext $ctx, AopExecutionContext $exCtx, AopInvocation $inv): mixed {
        /** @var Retryable $stereo */
        $stereo = $ctx->getStereoType();
        $beanClass = $ctx->getInterceptor()?->getClass()->getClass()->getName()
            ?? $ctx->getMethod()->getDeclaringClass()->getName();
        $ref = $ctx->getMethod()->getDelegate();
        $key = $beanClass . '::' . $ref->getName();
        $registry = RetryPolicyRegistry::of($ctx->getApplicationContext());
        $policy = $registry->resolve($stereo, $key);

        if (!$registry->isEnabled()) {
            return $inv->proceed();
        }
        if (RetryTxnGuard::isActiveFor($ctx)) {
            if (!isset($this->txnWarned[$key])) {
                $this->txnWarned[$key] = true;
                self::logWarning('#[Retryable] on ' . $key . ' skipped: called inside an existing transaction');
            }
            return $inv->proceed();
        }

        $m = $registry->fallbackFor($beanClass, $ref, $stereo);
        $recoverFor = $m === null ? null : static function (Throwable $t) use ($m, $exCtx, $ref): ?array {
            if (!FallbackMethodResolver::applies($m, $t)) {
                return null;
            }
            return [$m->getName(), static fn() => $m->invokeArgs(
                $exCtx->getObject(),
                FallbackMethodResolver::arguments($m, $t, $exCtx->getArguments(), $ref)
            )];
        };

        // Retries really wrap this call: an inner #[CircuitBreaker] leaves failures to them.
        $marker = $ref->getDeclaringClass()->getName() . '::' . $ref->getName();
        $retrying = $policy->maxAttempts() > 1;
        if ($retrying) {
            RetryingCalls::enter($marker);
        }
        try {
            return $registry->executor()->run(
                $stereo->name !== '' ? $stereo->name : $key,
                $policy,
                static fn(RetryContext $rc) => $inv->proceed(),
                $recoverFor,
                $registry->listeners()
            );
        } finally {
            if ($retrying) {
                RetryingCalls::leave($marker);
            }
        }
    }

    // The interceptor calls around() instead of begin(); the outer frame
    // never commits (its result is delivered through stopExecution()).
    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
    }
}
