<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\aop;

use dev\winterframework\core\aop\AopInterceptor;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\reflection\ref\RefMethod;

final class AopContext {

    /**
     * @param int $index position of the aspect in begin order (2.4+)
     * @param AopInterceptor|null $interceptor the interceptor running it (2.4+)
     */
    public function __construct(
        private AopStereoType $stereoType,
        private RefMethod $method,
        private ApplicationContext $appCtx,
        private int $index = 0,
        private ?AopInterceptor $interceptor = null
    ) {
    }

    /** Position of this aspect in begin order (after OrderedAopStereoType sorting). */
    public function getIndex(): int {
        return $this->index;
    }

    public function getInterceptor(): ?AopInterceptor {
        return $this->interceptor;
    }

    public function getStereoType(): AopStereoType {
        return $this->stereoType;
    }

    public function getMethod(): RefMethod {
        return $this->method;
    }

    public function getApplicationContext(): ApplicationContext {
        return $this->appCtx;
    }
}