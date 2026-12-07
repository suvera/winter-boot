<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\core\app\WinterModule;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\stereotype\Module;

/** Registers and so holds its own Greeter in init(), as a module providing a client would. */
#[Module]
class GreeterModule implements WinterModule {
    public function init(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        $ctxData->getBeanProvider()->registerInternalBean(new Greeter(), Greeter::class);
    }

    public function begin(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
    }
}
