<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

use dev\winterframework\ai\chat\Usage;

/** After each model call: the run's usage so far. */
final class UsageUpdated extends ChatEvent {
    public function __construct(public readonly Usage $usage, public readonly int $iteration) {
    }

    public function type(): string {
        return 'usage';
    }

    public function toArray(): array {
        return $this->usage->toArray() + ['iteration' => $this->iteration];
    }
}
