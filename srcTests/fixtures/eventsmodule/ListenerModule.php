<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsmodule;

use dev\winterframework\core\app\WinterModule;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\stereotype\Module;

/** Adds a listener class from init(), after the context is built (doc 11). */
#[Module]
class ListenerModule implements WinterModule {
    public function init(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        $ctx->addClass(ModuleListener::class);
    }

    public function begin(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
    }
}
