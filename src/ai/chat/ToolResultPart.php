<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** The result of one tool call, sent back to the model as text. */
final class ToolResultPart implements ContentPart {
    public function __construct(
        public readonly string $callId,
        public readonly string $name,
        public readonly string $text,
        public readonly bool $isError = false,
    ) {
    }
}
