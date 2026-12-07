<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** What one model call returned: the assistant message, why it stopped, and its usage. */
final class ChatResponse {
    public function __construct(
        public readonly Message $message,
        public readonly FinishReason $finishReason,
        public readonly Usage $usage = new Usage(),
        public readonly string $model = '',
        public readonly ?string $refusalCategory = null,
    ) {
    }

    public function text(): string {
        return $this->message->text();
    }

    /** @return list<ToolCallPart> */
    public function toolCalls(): array {
        return $this->message->toolCalls();
    }
}
