<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

/** One model call: the history, the tools and the options. */
final class ChatRequest {
    /**
     * @param list<Message> $messages
     * @param list<ToolSpec> $tools
     */
    public function __construct(
        public readonly array $messages,
        public readonly ?string $system = null,
        public readonly array $tools = [],
        public readonly ChatOptions $options = new ChatOptions(),
    ) {
    }
}
