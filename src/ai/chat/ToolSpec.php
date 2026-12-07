<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** A tool as the model sees it: provider-safe name, description, JSON Schema of the arguments. */
final class ToolSpec {
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema,
    ) {
    }
}
