<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiswooleapp;

use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\Service;

#[Service]
class AiSwooleTools {
    #[McpTool(name: 'ping.tool', description: 'Ping')]
    public function ping(int $n): string {
        return 'n=' . $n;
    }
}
