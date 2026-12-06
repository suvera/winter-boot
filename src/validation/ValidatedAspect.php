<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\validation\Validated;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * The aspect of #[Validated]: begin() checks the call's arguments. It keeps
 * no fields; per-call data stays in locals (one instance serves every
 * concurrent call of the method).
 */
final class ValidatedAspect implements WinterAspect {
    use Wlf4p;

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        /** @var Validated $attr */
        $attr = $ctx->getStereoType();
        if ($attr->isNoop()) {
            return;
        }

        $byName = self::argumentsByName($attr, $exCtx->getArguments());
        $run = self::validator($ctx->getApplicationContext())->validateParameters(
            $attr->getParameters(),
            $byName,
            $attr->groups,
            DefaultValidator::PHASE_ALL
        );
        if (!$run->hasViolations()) {
            return;
        }
        if ($attr->clientError) {
            throw $run->exception();
        }
        self::logWarning('Invalid arguments for ' . $attr->getMethodLabel() . '(): '
            . DefaultValidator::summarize($run->getViolations()));
        throw new MethodConstraintViolationException($run->getViolations(), $attr->getMethodLabel());
    }

    /**
     * Positional call arguments keyed by parameter name. The native path
     * passes only the arguments actually supplied, so an omitted optional
     * parameter takes its declared default.
     *
     * @return array<string, mixed>
     */
    public static function argumentsByName(Validated $attr, array $args): array {
        $byName = [];
        foreach ($attr->getMethod()?->getParameters() ?? [] as $param) {
            $pos = $param->getPosition();
            if (array_key_exists($pos, $args)) {
                $byName[$param->getName()] = $args[$pos];
            } else if (array_key_exists($param->getName(), $args)) {
                $byName[$param->getName()] = $args[$param->getName()];
            } else if ($param->isDefaultValueAvailable()) {
                $byName[$param->getName()] = $param->getDefaultValue();
            }
        }
        return $byName;
    }

    private static function validator(ApplicationContext $appCtx): DefaultValidator {
        try {
            if ($appCtx->hasBeanByClass(DefaultValidator::class)) {
                return $appCtx->beanByClass(DefaultValidator::class);
            }
        } catch (Throwable) {
            // fall through to a default instance
        }
        return new DefaultValidator($appCtx);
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
