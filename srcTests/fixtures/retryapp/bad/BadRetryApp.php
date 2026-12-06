<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\retryapp\bad;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture for RetryFallbackBootTest: its service names a fallbackMethod that does not exist. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\retryapp\\bad', __DIR__]]
)]
class BadRetryApp {
}
