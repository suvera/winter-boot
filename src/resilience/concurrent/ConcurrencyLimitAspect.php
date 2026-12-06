<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\concurrent;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * #[ConcurrencyLimit] (2.4+): takes a permit in begin() and releases it in
 * every terminal callback (commit, commitFailed, failed, beginFailed),
 * idempotently. Never writes to the current response: the 503's
 * Retry-After comes from the exception (ResponseHeadersSource).
 */
final class ConcurrencyLimitAspect implements WinterAspect {
    use Wlf4p;

    public const METRIC_REJECTED = 'resilience_concurrency_rejected';
    public const METRIC_IN_USE = 'resilience_concurrency_in_use';

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        /** @var ConcurrencyLimit $stereo */
        $stereo = $ctx->getStereoType();
        $where = self::where($ctx);
        $appCtx = $ctx->getApplicationContext();
        $limiter = ConcurrencyLimiterRegistry::of($appCtx)->forStereo($stereo, $where);

        $permit = $limiter->acquire($stereo->waitMs);
        if ($permit === null) {
            self::metric($ctx, self::METRIC_REJECTED, $limiter->name, 1);
            // Server side only: the client sees the generic 503 message.
            self::logInfo('Concurrency limit \'' . $limiter->name . '\' reached (' . $limiter->limit
                . '), rejected ' . $where);
            throw new ConcurrencyLimitExceededException($limiter->name, $limiter->limit);
        }
        self::metric($ctx, self::METRIC_IN_USE, $limiter->name, 1);
        $metricName = $limiter->name;
        $exCtx->setVariable(ConcurrencyLimit::class, new PermitHandle(static function () use ($permit, $ctx, $metricName): void {
            $permit->release();
            self::metric($ctx, self::METRIC_IN_USE, $metricName, -1);
        }));
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        self::release($exCtx);
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
        self::release($exCtx);
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
        self::release($exCtx);
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        self::release($exCtx);
    }

    private static function release(AopExecutionContext $exCtx): void {
        if ($exCtx->hasVariable(ConcurrencyLimit::class)) {
            $h = $exCtx->getVariable(ConcurrencyLimit::class);
            if ($h instanceof PermitHandle) {
                $h->release();
            }
        }
    }

    private static function where(AopContext $ctx): string {
        $m = $ctx->getMethod();
        return $m->getDeclaringClass()->getName() . '::' . $m->getName();
    }

    private static function metric(AopContext $ctx, string $metric, string $name, int $delta): void {
        try {
            $appCtx = $ctx->getApplicationContext();
            if ($appCtx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                $appCtx->beanByClass(PrometheusMetricRegistry::class)->incrBy($metric, $delta, ['name' => $name]);
            }
        } catch (Throwable $e) {
            self::logDebug('Could not record ' . $metric . ': ' . $e::class);
        }
    }
}
