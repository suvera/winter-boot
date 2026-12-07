<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\stereotype\WinterBootApplication;

/** Fixture for AiTest (doc 13 slice A1): the tool loop over #[McpTool] methods. */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\aiapp', __DIR__]]
)]
class AiApp {
}
