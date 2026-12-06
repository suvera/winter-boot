<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\WinterBootApplication;

/**
 * The fixture plus an application errorController bean that subclasses
 * ProblemDetailErrorController (srcTests/fixtures/webapp/problem).
 */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\webapp', __DIR__]],
    scanExcludeNamespaces: ['winterBootTests\\fixtures\\webapp\\ws']
)]
class ProblemFixtureApp {
}
