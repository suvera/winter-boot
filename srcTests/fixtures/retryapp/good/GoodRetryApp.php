<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\retryapp\good;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture for RetryFallbackBootTest: valid fallbacks, one provided by the bean subclass of an abstract base. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\retryapp\\good', __DIR__]]
)]
class GoodRetryApp {
}
