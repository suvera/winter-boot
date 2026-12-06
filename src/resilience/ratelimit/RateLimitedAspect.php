<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AopContextExecute;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\resilience\stereotype\RateLimited;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * #[RateLimited] on a service method (2.4+). On a controller endpoint it
 * does nothing: the dispatcher already checked the limit, once, before
 * the body was bound. Never writes to the current response; a refusal is
 * a RateLimitExceededException carrying Retry-After.
 */
final class RateLimitedAspect implements WinterAspect {
    use Wlf4p;
    use AopContextExecute;

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        /** @var RateLimited $stereo */
        $stereo = $ctx->getStereoType();
        $m = $ctx->getMethod();
        $declaring = $m->getDeclaringClass();
        // On a controller (also one inheriting the method) the dispatcher already checked the limit.
        $controller = \dev\winterframework\stereotype\RestController::class;
        $bean = $exCtx->getObject();
        if ($declaring->getAttributes($controller) !== []
            || (is_object($bean) && (new \ReflectionClass($bean))->getAttributes($controller) !== [])) {
            return;
        }
        $appCtx = $ctx->getApplicationContext();
        $registry = RateLimiterRegistry::of($appCtx);
        if ($registry === null) {
            return;
        }
        $name = $stereo->name !== '' ? $stereo->name : $declaring->getName() . '::' . $m->getName();
        $limiter = $registry->get($name);
        $args = $exCtx->getArguments();
        $expand = static fn(): string => self::buildNameByContext($stereo->getNameObject(), $ctx, $exCtx->getObject(), $args);
        [$source, $raw] = $registry->keyFor($stereo, $appCtx->getCurrentHttpRequest(), $args, $expand, $name);
        $d = $limiter->acquireKey($source, $raw, $stereo->cost);
        if (!$d->allowed) {
            self::logInfo('Rate limit \'' . $name . '\' refused ' . $declaring->getName() . '::' . $m->getName()
                . ' (key source ' . $source . ')');
            throw new RateLimitExceededException($name, $d, [], $source);
        }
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
