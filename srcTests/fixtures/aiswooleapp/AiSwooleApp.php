<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiswooleapp;

use dev\winterframework\stereotype\WinterBootApplication;

/**
 * Fixture for AiSwooleTest: the framework AnthropicChatModel calls a canned
 * Messages API served by this same server (/fake/v1/messages).
 */
#[WinterBootApplication(
    configDirectory: [__DIR__],
    scanNamespaces: [['winterBootTests\\fixtures\\aiswooleapp', __DIR__]]
)]
class AiSwooleApp {
}
