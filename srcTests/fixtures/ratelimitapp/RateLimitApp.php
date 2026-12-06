<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\ratelimitapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for RateLimitGuardTest (doc 07); booted by boot-app.php in a subprocess. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\ratelimitapp', __DIR__]]
)]
class RateLimitApp {
}
