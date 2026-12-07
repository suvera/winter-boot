<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\stereotype\mcp\McpTool;
use dev\winterframework\stereotype\Service;

#[Service]
class AiTools {
    public static int $refunds = 0;

    #[McpTool(name: 'order.status', description: 'Status of an order')]
    public function status(int $id): array {
        return ['id' => $id, 'status' => 'shipped'];
    }

    #[McpTool(name: 'order.refund', description: 'Refund an order')]
    public function refund(int $id): string {
        self::$refunds++;
        return 'refunded ' . $id;
    }

    #[McpTool(name: 'admin.report', description: 'Admin only')]
    public function report(int $id): string {
        return 'secret report';
    }
}
