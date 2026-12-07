<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\util\concurrent\CancellationToken;

/**
 * A chat model behind one provider (2.4+). One call, streamed: every text
 * chunk goes to $onText as it arrives; the complete response is returned.
 * A cancelled call returns what arrived so far with FinishReason::Cancelled.
 * Failures throw {@see \dev\winterframework\ai\exception\AiException}.
 * Implementations are stateless and shared by all coroutines of a worker.
 */
interface ChatModel {

    /** @param callable(string): void $onText */
    public function stream(ChatRequest $request, callable $onText, ?CancellationToken $cancel = null): ChatResponse;

    /** "anthropic", "openai", ... (ProviderParts are replayed only to the same provider and model). */
    public function getProvider(): string;

    /** The model used when ChatOptions::$model is null. */
    public function getDefaultModel(): string;

    /** Longest tool name the provider accepts. */
    public function maxToolNameLength(): int;
}
