<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\core\app\WinterModule;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\stereotype\Module;

#[Module]
class RecordingModule implements WinterModule {
    public static bool $begun = false;

    public function init(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
    }

    public function begin(ApplicationContext $ctx, ApplicationContextData $ctxData): void {
        self::$begun = true;
    }
}
