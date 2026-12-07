<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\versionapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture app for ApiVersionSwooleTest (doc 10): v1 and v2 of one route under concurrency. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\versionapp', __DIR__]]
)]
class VersionApp {
}
