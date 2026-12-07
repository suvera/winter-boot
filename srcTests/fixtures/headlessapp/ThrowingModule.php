<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\core\app\WinterModule;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\stereotype\Module;

/** Stands for a module whose begin() connects somewhere unreachable. */
#[Module]
class ThrowingModule implements WinterModule {
    public static bool $initialised = false;

    public function init(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        self::$initialised = true;
    }

    public function begin(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        throw new \RuntimeException('begin() must not run in a headless boot');
    }
}
