<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

final class RunStarted extends ChatEvent {
    public function __construct(public readonly string $runId, public readonly string $model) {
    }

    public function type(): string {
        return 'run.started';
    }

    public function toArray(): array {
        return ['runId' => $this->runId, 'model' => $this->model];
    }
}
