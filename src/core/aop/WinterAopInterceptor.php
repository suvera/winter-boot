<?php
/** @noinspection PhpStatementHasEmptyBodyInspection */
/** @noinspection PhpUnhandledExceptionInspection */
declare(strict_types=1);

namespace dev\winterframework\core\aop;

use dev\winterframework\core\aop\ex\AopStopExecution;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\aop\AroundAspect;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\PropagatesCommitFailure;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

class WinterAopInterceptor implements AopInterceptor {
    use Wlf4p;

    /**
     * @var AopContext[]
     */
    private array $aopContexts = [];

    /**
     * @var WinterAspect[]
     */
    private array $aspects = [];

    public function __construct(
        protected ClassResource $class,
        protected MethodResource $method,
        protected ApplicationContextData $ctxData,
        protected ApplicationContext $appCtx
    ) {
        $this->init();
    }

    private function init(): void {
        foreach (self::orderedAopAttributes($this->method->getAttributes()) as $idx => $attribute) {
            $this->aopContexts[] = new AopContext(
                $attribute,
                $this->method->getMethod(),
                $this->appCtx,
                $idx,
                $this
            );
            $this->aspects[] = $attribute->getAspect();
        }
    }

    /**
     * The AOP attributes of a method in begin order: ascending
     * OrderedAopStereoType::getOrder() (plain AopStereoType = 0), equal
     * orders in declaration order (stable).
     *
     * @param iterable<object> $attributes
     * @return AopStereoType[]
     */
    public static function orderedAopAttributes(iterable $attributes): array {
        $ordered = [];
        $pos = 0;
        foreach ($attributes as $attribute) {
            if (!$attribute instanceof AopStereoType) {
                continue;
            }
            $order = $attribute instanceof OrderedAopStereoType ? $attribute->getOrder() : 0;
            $ordered[] = [$order, $pos++, $attribute];
        }
        usort($ordered, fn(array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_column($ordered, 2);
    }

    public function getClass(): ClassResource {
        return $this->class;
    }

    public function getMethod(): MethodResource {
        return $this->method;
    }

    public function aspectBegin(AopExecutionContext $exCtx): void {
        $skipAll = false;
        foreach ($this->aopContexts as $idx => $aopCtx) {
            if ($skipAll) {
                $exCtx->addSkippedAspect($idx);
                continue;
            }
            // 2.4+: aspects pre-skipped by an around aspect's re-entry (the
            // outer frame runs them) never begin in the inner frame.
            if ($exCtx->isSkippedAspect($idx)) {
                continue;
            }
            $hasException = false;

            try {
                $aspect = $this->aspects[$idx];
                if ($aspect instanceof AroundAspect) {
                    // The aspect drives the rest of the pipeline itself; its
                    // result ends this frame like a stopExecution().
                    $inv = new AopInvocation($this, $exCtx, $idx + 1);
                    try {
                        $result = $aspect->around($aopCtx, $exCtx, $inv);
                    } finally {
                        $inv->complete();
                    }
                    $exCtx->stopExecution($result);
                } else {
                    $aspect->begin($aopCtx, $exCtx);
                }
            } catch (Throwable $e) {
                $exCtx->setBeginFailed();
                $exCtx->setException($e);

                $hasException = true;
                $this->aspectBeginFailed($idx, $exCtx, $e);
                throw $e;
            }

            if ($exCtx->isStopExecution()) {
                if (!$hasException) {
                    $this->aspectBeginFailed($idx, $exCtx, new AopStopExecution('execution stopped explicitly'));
                }
                break;
            } else if ($exCtx->isSkipExecutionMe()) {

                $exCtx->addSkippedAspect($idx);
                $exCtx->setExecutionOk();

            } else if ($exCtx->isSkipExecutionOthers()) {
                $skipAll = true;
                $exCtx->setExecutionOk();
            }
        }
    }

    private function aspectBeginFailed(int $idx, AopExecutionContext $exCtx, Throwable $e): void {
        for ($i = $idx; $i >= 0; $i--) {
            if ($exCtx->isSkippedAspect($i)) {
                continue;
            }
            try {
                $this->aspects[$i]->beginFailed($this->aopContexts[$i], $exCtx, $e);
            } catch (Throwable $handlerEx) {
                self::logException($handlerEx, 'Aspect beginFailed handler call failed, for Type "'
                    . get_class($this->aopContexts[$i]->getStereoType()) . '" on Method '
                    . ReflectionUtil::getFqName($this->aopContexts[$i]->getMethod())
                    . '. ');
            }
        }

    }

    public function aspectFailed(AopExecutionContext $exCtx, Throwable $e): void {
        foreach ($this->aopContexts as $idx => $aopCtx) {

            if ($exCtx->isSkippedAspect($idx)) {
                continue;
            }

            try {
                $this->aspects[$idx]->failed($aopCtx, $exCtx, $e);
            } catch (Throwable $handlerEx) {
                self::logException($handlerEx, 'Aspect fail handler call failed, for Type "'
                    . get_class($aopCtx->getStereoType()) . '" on Method '
                    . ReflectionUtil::getFqName($aopCtx->getMethod())
                    . '. ');
            }
        }
    }

    /**
     * Commit every aspect. A failing aspect gets commitFailed() and the
     * remaining aspects still commit (e.g. locks are still released). The
     * first failure of a PropagatesCommitFailure aspect (a transaction that
     * did not commit) is then rethrown so the caller never sees a normal
     * return; other commit failures are logged and swallowed.
     */
    public function aspectCommit(AopExecutionContext $exCtx, mixed $result): void {
        $propagate = null;
        foreach ($this->aspects as $i => $aspect) {

            if ($exCtx->isSkippedAspect($i)) {
                continue;
            }

            try {
                $aspect->commit($this->aopContexts[$i], $exCtx, $result);
            } catch (Throwable $e) {
                $exCtx->setCommitFailed();
                $exCtx->setException($e);

                $this->aspectCommitFailed(
                    $i,
                    $exCtx,
                    $result,
                    $e
                );
                if ($propagate === null && $aspect instanceof PropagatesCommitFailure) {
                    $propagate = $e;
                }
            }
        }

        if ($propagate !== null) {
            $exCtx->setPropagatedCommitFailure($propagate);
            throw $propagate;
        }
    }

    private function aspectCommitFailed(
        int $idx,
        AopExecutionContext $exCtx,
        mixed $result,
        Throwable $e
    ): void {
        try {
            $this->aspects[$idx]->commitFailed($this->aopContexts[$idx], $exCtx, $result, $e);
        } catch (Throwable $handlerError) {
            // Keep committing the remaining aspects; the original failure
            // is the one that matters.
            self::logException($handlerError, 'Aspect commitFailed handler call failed on Method '
                . ReflectionUtil::getFqName($this->aopContexts[$idx]->getMethod()) . '. ');
        }
    }

}