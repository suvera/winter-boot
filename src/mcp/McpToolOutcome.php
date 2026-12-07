<?php
declare(strict_types=1);

namespace dev\winterframework\mcp;

/** What one {@see McpToolExecutor::execute()} produced (2.4+). */
final class McpToolOutcome {
    /**
     * @param string $status McpInvocationResult::OK|TOOL_ERROR|DENIED|INTERNAL
     * @param array $result the exact tools/call result array /mcp sends
     */
    public function __construct(
        public readonly string $status,
        public readonly array $result,
    ) {
    }

    public function isOk(): bool {
        return ($this->result['isError'] ?? true) === false;
    }

    /** The first text content (what /mcp sends as content[0].text). */
    public function text(): string {
        $text = $this->result['content'][0]['text'] ?? '';
        return is_string($text) ? $text : '';
    }
}
