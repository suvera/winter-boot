<?php

declare(strict_types=1);

namespace winterBootTests\Support;

use dev\winterframework\core\aop\AopInterceptorRegistry;
use dev\winterframework\core\aop\NativeAopDriver;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\reflection\ClassResourceScanner;
use dev\winterframework\stereotype\aop\AopStereoType;

/**
 * Advises service methods through the winter_boot extension, as boot does:
 * every scanned method carrying an AOP attribute is registered and advised.
 * Call deactivate() in a finally block.
 */
final class NativeAdvice {

    /** @param string[] $classes */
    public static function activate(array $classes, ApplicationContext $appCtx): AopInterceptorRegistry {
        $registry = new AopInterceptorRegistry(new ApplicationContextData(), $appCtx);
        foreach ($classes as $class) {
            $res = ClassResourceScanner::getDefaultScanner()->scanDefaultClass($class);
            foreach ($res->getMethods() as $m) {
                foreach ($m->getAttributes() as $attr) {
                    if ($attr instanceof AopStereoType) {
                        $registry->register($res, $m);
                        winter_boot_advise($class, $m->getMethod()->getShortName());
                        break;
                    }
                }
            }
        }
        NativeAopDriver::setNativeActive(true);
        NativeAopDriver::boot($registry, $appCtx);
        return $registry;
    }

    public static function deactivate(): void {
        NativeAopDriver::setNativeActive(false);
        NativeAopDriver::clearBypass();
    }
}
