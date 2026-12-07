<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\core\app\ApplicationReadyEvent;
use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\OnApplicationReady;

#[Component]
#[OnApplicationReady]
class ReadyProbe implements ApplicationReadyEvent {
    public static bool $ran = false;

    public function onApplicationReady(): void {
        self::$ran = true;
    }
}
