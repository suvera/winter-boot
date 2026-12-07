<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** Tokens of one call or of a whole run. Input includes prompt-cache reads and writes. */
final class Usage {
    public function __construct(
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
    }

    public function plus(Usage $other): self {
        return new self($this->inputTokens + $other->inputTokens, $this->outputTokens + $other->outputTokens);
    }

    public function total(): int {
        return $this->inputTokens + $this->outputTokens;
    }

    public function toArray(): array {
        return ['inputTokens' => $this->inputTokens, 'outputTokens' => $this->outputTokens];
    }
}
