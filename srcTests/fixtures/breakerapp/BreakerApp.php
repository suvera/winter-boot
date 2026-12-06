<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\breakerapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for CircuitBreakerBootTest (doc 07 slice B), booted by fixtures/boot-app.php. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\breakerapp', __DIR__]]
)]
class BreakerApp {
}
