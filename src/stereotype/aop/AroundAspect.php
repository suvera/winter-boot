<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\aop;

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\AopInvocation;

/**
 * An aspect that wraps the call instead of only observing it (2.4+): it
 * decides when, and how often, the rest of the pipeline runs through
 * AopInvocation::proceed(). Each proceed() runs the aspects ordered after
 * this one plus the body, as one nested call.
 *
 * around() is called instead of begin(). Its return value is the call's
 * result (delivered through stopExecution()); a throw propagates unchanged.
 * Aspects ordered before an around aspect therefore get
 * beginFailed(AopStopExecution) after success and never commit().
 *
 * Needs native interception (the winter_boot extension): proceed() fails
 * closed with an AopException when the method is not natively advised, so
 * around aspects are for service and component methods, not controllers.
 * Keep the aspect stateless; per-call state lives in locals or $exCtx.
 */
interface AroundAspect extends WinterAspect {
    public function around(AopContext $ctx, AopExecutionContext $exCtx, AopInvocation $inv): mixed;
}
