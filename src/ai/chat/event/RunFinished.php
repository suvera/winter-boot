<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\RunStatus;
use dev\winterframework\ai\chat\Usage;

/** Last event of a run that did not fail (completed or cancelled). */
final class RunFinished extends ChatEvent {
    public function __construct(
        public readonly RunStatus $status,
        public readonly ?FinishReason $finishReason,
        public readonly Usage $usage,
    ) {
    }

    public function type(): string {
        return 'run.finished';
    }

    public function toArray(): array {
        return ['status' => $this->status->value, 'finishReason' => $this->finishReason?->value, 'usage' => $this->usage->toArray()];
    }
}
