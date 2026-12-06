<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\AopInvocation;
use dev\winterframework\resilience\retry\RetryingCalls;
use dev\winterframework\resilience\stereotype\CircuitBreaker;
use dev\winterframework\resilience\support\FallbackMethodResolver;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AroundAspect;
use Throwable;

/**
 * #[CircuitBreaker] (2.4+): asks the breaker for permission, runs the inner
 * pipeline (aspects ordered after -400, then the body), records the outcome,
 * then runs the fallback or rethrows. Stateless: one instance serves every
 * method and coroutine.
 *
 * The fallback runs for a refused call (CallNotPermittedException), and for
 * a recorded failure unless a #[Retryable] is really retrying this call (it
 * is enabled, not skipped inside a transaction, and allows more than one
 * attempt): a fallback value would end the retries after the first failed
 * attempt. Then the failure goes on to the retry, and
 * #[Retryable(fallbackMethod)] covers the end of the retries.
 */
final class CircuitBreakerAspect implements AroundAspect {

    public function around(AopContext $ctx, AopExecutionContext $exCtx, AopInvocation $inv): mixed {
        /** @var CircuitBreaker $stereo */
        $stereo = $ctx->getStereoType();
        $registry = CircuitBreakerRegistry::of($ctx->getApplicationContext());
        if ($registry === null || !$registry->isActive()) {
            return $inv->proceed();
        }
        $handle = $registry->get($stereo->name);
        $ref = $ctx->getMethod()->getDelegate();
        $beanClass = $ctx->getInterceptor()?->getClass()->getClass()->getName() ?? $ref->getDeclaringClass()->getName();
        $m = $registry->fallbackFor($beanClass, $ref, $stereo);
        $fallback = null;
        if ($m !== null) {
            // Read at failure time: an enclosing #[Retryable] that really retries this call.
            $marker = $ref->getDeclaringClass()->getName() . '::' . $ref->getName();
            $onFailure = static fn(): bool => !RetryingCalls::isRetrying($marker);
            $fallback = static function (Throwable $t) use ($m, $exCtx, $ref, $onFailure): mixed {
                if ((!$t instanceof CallNotPermittedException && !$onFailure()) || !FallbackMethodResolver::applies($m, $t)) {
                    throw $t;
                }
                return $m->invokeArgs($exCtx->getObject(), FallbackMethodResolver::arguments($m, $t, $exCtx->getArguments(), $ref));
            };
        }
        return $handle->execute(static fn() => $inv->proceed(), $fallback);
    }

    // The interceptor calls around() instead of these.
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
