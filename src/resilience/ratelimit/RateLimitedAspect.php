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

    /** A request-mapped method (GetMapping and the others extend RequestMapping). */
    public static function isRoute(\ReflectionMethod $m): bool {
        return $m->getAttributes(\dev\winterframework\stereotype\web\RequestMapping::class,
                \ReflectionAttribute::IS_INSTANCEOF) !== [];
    }

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        /** @var RateLimited $stereo */
        $stereo = $ctx->getStereoType();
        $m = $ctx->getMethod();
        $declaring = $m->getDeclaringClass();
        // A controller's route was already checked by the dispatcher; any other method
        // (a helper on a controller included) is limited here.
        if (self::isRoute($m->getDelegate())) {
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
