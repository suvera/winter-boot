<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\ai\tool\ToolCallback;
use dev\winterframework\util\concurrent\CancellationToken;

/** @internal The frozen input of one run. */
final class RunSpec {
    /**
     * @param list<Message> $messages
     * @param list<string|ToolCallback> $tools
     */
    public function __construct(
        public readonly array $messages,
        public readonly ?string $system,
        public readonly array $tools,
        public readonly ChatOptions $options,
        public readonly int $maxIterations,
        public readonly int $maxRunTokens,
        public readonly ?CancellationToken $cancel,
    ) {
    }
}
