<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\Schema;

use dev\winterframework\mcp\schema\McpSchemaDeriver;
use ReflectionClass;
use winterBootTests\Fixtures\Mcp\Address;
use winterBootTests\Fixtures\Mcp\CategoryNode;
use winterBootTests\Fixtures\Mcp\CreateOrder;
use winterBootTests\Fixtures\Mcp\OrderLine;
use winterBootTests\Fixtures\Mcp\OrderView;

/**
 * MCP schema output for the MCP fixtures. mcp-golden.json was written
 * by this code before the shared schema package existed; the extraction
 * must reproduce it byte for byte.
 */
final class McpGolden {

    public static function render(): string {
        $out = [];
        foreach ([CreateOrder::class, OrderView::class, CategoryNode::class, Address::class, OrderLine::class] as $class) {
            foreach (['input' => McpSchemaDeriver::forInput(), 'output' => McpSchemaDeriver::forOutput()] as $mode => $d) {
                $root = $d->rootObjectSchema($class, 'root');
                $out[$class][$mode] = ['root' => $root, 'defs' => $d->getDefs()];
            }
        }
        $ctx = new ReflectionClass(OrderView::class);
        foreach (['list<OrderView>', 'array<string, OrderLine|null>', 'array{id: int, tags?: list<string>}', 'int|string|null', 'OrderStatus'] as $doc) {
            $d = McpSchemaDeriver::forOutput();
            $out['value'][$doc] = ['schema' => $d->valueSchema(null, $doc, $ctx, 'v'), 'defs' => $d->getDefs()];
        }
        $d = McpSchemaDeriver::forRestOutput();
        $out['rest']['OrderStatus'] = $d->valueSchema(null, 'list<OrderStatus>', $ctx, 'v');
        return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
