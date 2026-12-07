<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

/** $outcome: ok | tool_error | denied | internal | unknown_tool | invalid_arguments */
final class ToolCallFinished extends ChatEvent {
    public function __construct(
        public readonly string $callId,
        public readonly string $tool,
        public readonly string $outcome,
        public readonly float $ms,
    ) {
    }

    public function type(): string {
        return 'tool.finished';
    }

    public function toArray(): array {
        return ['callId' => $this->callId, 'tool' => $this->tool, 'outcome' => $this->outcome, 'ms' => round($this->ms, 1)];
    }
}
