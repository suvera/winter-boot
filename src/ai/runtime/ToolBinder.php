<?php
declare(strict_types=1);

namespace dev\winterframework\ai\runtime;

use dev\winterframework\ai\exception\ToolBindingException;
use dev\winterframework\ai\tool\McpToolCallback;
use dev\winterframework\ai\tool\ToolCallback;
use dev\winterframework\mcp\McpToolExecutor;
use dev\winterframework\web\http\HttpRequest;

/**
 * Resolves the tools(...) sources of a run, once, before any model call:
 *  - a ToolCallback instance: used as is;
 *  - an exact #[McpTool] name: that tool (an unknown name fails the run);
 *  - a glob ("order_*"): every matching #[McpTool];
 *  - a class name: every #[McpTool] method of that class.
 * #[McpTool] tools need the web application and a current HTTP request
 * (they run as that caller, through the /mcp pipeline). A tool that an
 * McpToolInterceptor hides from the request is left out, as if absent.
 */
final class ToolBinder {
    public const MAX_TOOLS = 128;

    private function __construct() {
    }

    /**
     * @param list<string|ToolCallback> $sources
     * @return list<ToolCallback>
     */
    public static function bind(array $sources, ?McpToolExecutor $executor, ?HttpRequest $request): array {
        $out = [];
        $add = static function (ToolCallback $t) use (&$out): void {
            $out[$t->getName() . "\0" . spl_object_id($t)] = $t;
        };
        $mcp = [];
        foreach ($sources as $source) {
            if ($source instanceof ToolCallback) {
                $add($source);
                continue;
            }
            if ($executor === null) {
                throw new ToolBindingException($source, '#[McpTool] tools need the web application with at least one #[McpTool]');
            }
            if ($request === null) {
                throw new ToolBindingException($source, '#[McpTool] tools run as the caller and need a current HTTP request');
            }
            $registry = $executor->getRegistry();
            if (str_contains($source, '\\')) {
                $class = ltrim($source, '\\');
                $found = array_filter($registry->all(), static fn($d) => $d->className === $class);
                if ($found === []) {
                    throw new ToolBindingException($source, 'the class has no #[McpTool] methods');
                }
            } elseif (strpbrk($source, '*?[') !== false) {
                $found = array_filter($registry->all(), static fn($d) => fnmatch($source, $d->name));
            } else {
                $tool = $registry->find($source);
                if ($tool === null) {
                    throw new ToolBindingException($source, 'no #[McpTool] has this name');
                }
                $found = [$tool];
            }
            foreach ($found as $definition) {
                if (!isset($mcp[$definition->name]) && $executor->isVisible($definition, $request)) {
                    $mcp[$definition->name] = new McpToolCallback($definition, $executor);
                    $add($mcp[$definition->name]);
                }
            }
        }
        if (count($out) > self::MAX_TOOLS) {
            throw new ToolBindingException('*', 'a run can bind at most ' . self::MAX_TOOLS . ' tools');
        }
        return array_values($out);
    }
}
