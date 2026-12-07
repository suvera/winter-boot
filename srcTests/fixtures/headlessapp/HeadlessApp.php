<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture starter for HeadlessBootTest (doc 09 headless-boot contract). */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\headlessapp', __DIR__]],
    eager: true
)]
class HeadlessApp {
}
