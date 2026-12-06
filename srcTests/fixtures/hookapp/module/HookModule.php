<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp\module;

use dev\winterframework\core\app\WinterModule;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\stereotype\Module;
use winterBootTests\fixtures\hookapp\OrderLog;
use winterBootTests\Fixtures\Hooks\HookCallerResolver;

/** Registers its interceptor and argument resolver in init(), as the security module does. */
#[Module]
class HookModule implements WinterModule {
    public function init(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        $ctxData->getInterceptorRegistry()->addInterceptor(new OrderLog('module'), '.*');
        $ctxData->getInterceptorRegistry()->addArgumentResolver(new HookCallerResolver());
    }

    public function begin(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
    }
}
