<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\schedapp;

use dev\winterframework\stereotype\WinterBootApplication;
use dev\winterframework\stereotype\task\EnableScheduling;

/** A separate fixture app with a scheduler process (design 05 Swoole tests). */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\schedapp', __DIR__]]
)]
#[EnableScheduling]
class SchedFixtureApp {
}
