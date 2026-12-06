<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\concurrent;

use Attribute;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\stereotype\util\NamedComponent;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\util\concurrent\LockableAspect;
use dev\winterframework\util\concurrent\LockManager;
use TypeError;
use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\builtin\WinterTypeError;

#[Attribute(Attribute::TARGET_METHOD)]
class Lockable implements AopStereoType {
    use StereoTypeValidations;
    use NamedComponent;

    private WinterAspect $aspect;

    public function __construct(
        public string $name,
        public int $ttlSeconds = 0,
        public int $waitMilliSecs = 0,
        public string $lockManager = ''
    ) {
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);

        // lockManager is a bean name (e.g. "redisLockManager") or a class name.
        // Only a class name can be checked here; bean names resolve at call time.
        if (!empty($this->lockManager)
            && class_exists($this->lockManager)
            && !is_a($this->lockManager, LockManager::class, true)) {
            throw new WinterTypeError("LockManager provided for #[Lockable] attribute must implement "
                . LockManager::class . ' at the method '
                . ReflectionUtil::getFqName($ref))->withWinterErrorCode(AttrError::MUST_IMPLEMENT_INTERFACE);
        }
        if ($this->waitMilliSecs < 0 || $this->ttlSeconds < 0) {
            throw new WinterTypeError('#[Lockable] waitMilliSecs and ttlSeconds must not be negative at the method '
                . ReflectionUtil::getFqName($ref))->withWinterErrorCode(AttrError::NEGATIVE_LOCK_TIMING);
        }

        $this->validateAopMethod($ref, 'Lockable');

        $this->initNameObject($this->name);
    }

    public function getAspect(): WinterAspect {
        if (!isset($this->aspect)) {
            $this->aspect = new LockableAspect();
        }
        return $this->aspect;
    }


}