<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/**
 * A provider-specific block kept verbatim (Anthropic thinking and
 * redacted_thinking blocks). It is sent back unchanged only to the same
 * provider and model that produced it, and dropped for any other.
 */
final class ProviderPart implements ContentPart {
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly array $block,
    ) {
    }

    public function matches(string $provider, string $model): bool {
        return $this->provider === $provider && $this->model === $model;
    }
}
