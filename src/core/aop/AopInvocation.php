<?php
declare(strict_types=1);

namespace dev\winterframework\core\aop;

use dev\winterframework\core\aop\ex\AopException;
use Throwable;
use dev\winterframework\exception\code\AopError;

/**
 * The rest of the pipeline as seen by an AroundAspect (2.4+): proceed()
 * runs the aspects ordered after the around aspect and the method body as
 * one nested, natively intercepted call, and returns its result or throws
 * its exception unchanged. One instance per intercepted call.
 */
final class AopInvocation {
    private bool $running = false;
    private bool $completed = false;
    private int $attempt = 0;

    public function __construct(
        private AopInterceptor $interceptor,
        private AopExecutionContext $exCtx,
        private int $fromIndex
    ) {
    }

    /**
     * Runs the inner pipeline once more.
     *
     * @param array|null $args positional arguments; null = the original ones
     * @throws AopException when called concurrently, after the call
     *         completed, or for a method that is not natively advised
     */
    public function proceed(?array $args = null): mixed {
        if ($this->completed) {
            throw new AopException('AOP invocation already completed')
                ->withWinterErrorCode(AopError::AROUND_PROCEED_REUSED);
        }
        if ($this->running) {
            throw new AopException('AOP invocation already in progress')
                ->withWinterErrorCode(AopError::AROUND_PROCEED_REUSED);
        }
        $class = $this->interceptor->getClass()->getClass()->getName();
        $method = $this->interceptor->getMethod()->getMethod()->getShortName();
        if (!self::isNativelyAdvised($class, $method)) {
            throw new AopException('around advice requires native interception: ' . $class . '::' . $method)
                ->withWinterErrorCode(AopError::AROUND_NOT_ADVISED);
        }

        $this->running = true;
        $this->attempt++;
        // Nothing yields between arm() and the begin() that consumes it.
        AopReentry::arm($class, $method, $this->fromIndex);
        try {
            /** @var \ReflectionMethod $ref */
            $ref = $this->interceptor->getMethod()->getMethod()->getDelegate();
            return $ref->invokeArgs($this->exCtx->getObject(), $args ?? $this->exCtx->getArguments());
        } finally {
            AopReentry::disarm($class, $method);
            $this->running = false;
        }
    }

    /** Number of proceed() calls so far (1-based once started). */
    public function getAttempt(): int {
        return $this->attempt;
    }

    public function getArguments(): array {
        return $this->exCtx->getArguments();
    }

    /** @internal called by the interceptor when around() returned or threw */
    public function complete(): void {
        $this->completed = true;
    }

    private static function isNativelyAdvised(string $class, string $method): bool {
        if (!NativeAopDriver::isNativeActive() || !function_exists('winter_boot_is_advised')) {
            return false;
        }
        try {
            return (bool)winter_boot_is_advised($class, $method);
        } catch (Throwable) {
            return false;
        }
    }
}
