<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\ai\exception\AiException;

/** Outcome of one run (2.4+). */
final class ChatResult {
    /** @param list<Message> $messages the whole history of the run: the input, then every model and tool message */
    public function __construct(
        public readonly RunStatus $status,
        public readonly ?ChatResponse $last,
        public readonly string $runId,
        public readonly Usage $usage,
        public readonly int $iterations,
        public readonly array $messages,
        public readonly ?AiException $error = null,
    ) {
    }

    /** Text of the last model response ("" when there was none). */
    public function text(): string {
        return $this->last?->text() ?? '';
    }

    public function finishReason(): ?FinishReason {
        return $this->last?->finishReason;
    }

    public function isCompleted(): bool {
        return $this->status === RunStatus::Completed;
    }
}
