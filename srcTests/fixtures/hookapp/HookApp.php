<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for ModuleInterceptorOrderTest (doc 06 C1/C3); booted by boot-hookapp.php in a subprocess. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\hookapp', __DIR__]]
)]
class HookApp {
}
