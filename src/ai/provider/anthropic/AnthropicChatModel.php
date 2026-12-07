<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\anthropic;

use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\provider\HttpChatModel;
use dev\winterframework\ai\provider\StreamAssembler;

/**
 * Claude through the Anthropic Messages API (2.4+), always streamed.
 * Thinking blocks the model returns are kept as ProviderParts and sent
 * back unchanged within the run, as the API requires.
 */
class AnthropicChatModel extends HttpChatModel {

    public function getProvider(): string {
        return 'anthropic';
    }

    public function maxToolNameLength(): int {
        return 128;
    }

    protected function url(): string {
        return $this->props->baseUrl . '/v1/messages';
    }

    protected function headers(): array {
        return [
            'x-api-key' => $this->props->apiKey,
            'anthropic-version' => $this->props->apiVersion,
            'Accept' => 'text/event-stream',
        ];
    }

    protected function body(ChatRequest $request): array {
        return AnthropicWire::body($request, $this->props);
    }

    protected function newAssembler(ChatRequest $request): StreamAssembler {
        return new AnthropicStreamAssembler($request->options->model ?? $this->props->model);
    }
}
