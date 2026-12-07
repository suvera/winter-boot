<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/**
 * A tool call the model asked for. $name is the name the provider saw
 * (provider-safe); $arguments is null when the model sent invalid JSON,
 * in which case the tool never runs.
 */
final class ToolCallPart implements ContentPart {
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?array $arguments,
        /** The JSON the model sent, kept to replay it byte-faithfully (nested {} stays an object). */
        public readonly ?string $rawArguments = null,
    ) {
    }
}
