<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

final class ToolCallStarted extends ChatEvent {
    public function __construct(public readonly string $callId, public readonly string $tool) {
    }

    public function type(): string {
        return 'tool.started';
    }

    public function toArray(): array {
        return ['callId' => $this->callId, 'tool' => $this->tool];
    }
}
