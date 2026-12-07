<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat\event;

final class TextDelta extends ChatEvent {
    public function __construct(public readonly string $text) {
    }

    public function type(): string {
        return 'text.delta';
    }

    public function toArray(): array {
        return ['text' => $this->text];
    }
}
