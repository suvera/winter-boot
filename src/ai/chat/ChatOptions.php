<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** Per-call options; null means the configured default. */
final class ChatOptions {
    public function __construct(
        public readonly ?string $model = null,
        public readonly ?int $maxTokens = null,
        /** Anthropic only: low|medium|high|xhigh|max. */
        public readonly ?string $effort = null,
    ) {
    }
}
