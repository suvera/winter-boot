<?php
declare(strict_types=1);

namespace dev\winterframework\ai\tool;

use dev\winterframework\web\http\HttpRequest;

/**
 * A tool the model may call during a run (2.4+): an #[McpTool] method
 * ({@see McpToolCallback}) or a closure ({@see CallableToolCallback}).
 */
interface ToolCallback {
    /** Original name, shown in logs and events (mapped to a provider-safe name on the wire). */
    public function getName(): string;

    public function getDescription(): string;

    /** JSON Schema of the arguments object; arguments are validated against it before call(). */
    public function getInputSchema(): array;

    /**
     * Runs the tool. Must not throw for expected failures: return
     * ToolResult::error(). A Throwable becomes "internal error" for the
     * model and is logged.
     */
    public function call(array $arguments, ?HttpRequest $request): ToolResult;
}
