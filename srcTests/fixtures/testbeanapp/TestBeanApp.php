<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture starter for WinterTestApplicationTest (doc 09): eager, so overrides must land before beans are built. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\testbeanapp', __DIR__]],
    eager: true
)]
class TestBeanApp {
}
