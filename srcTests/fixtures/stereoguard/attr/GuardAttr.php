<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\stereoguard\attr;

use Attribute;
use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\aop\RequiresBeanStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\RequiresModuleStereoType;
use Throwable;

/** A security-like method attribute: needs a bean and the fixture module. */
#[Attribute(Attribute::TARGET_METHOD)]
final class GuardAttr implements AopStereoType, RequiresBeanStereoType, RequiresModuleStereoType {
    public static function requiredModule(): string {
        return 'winterBootTests\fixtures\stereoguard\attr\GuardModule';
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return new class implements WinterAspect {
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
        };
    }

    public function init(object $ref): void {
    }
}
