<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\openai;

use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\provider\HttpChatModel;
use dev\winterframework\ai\provider\StreamAssembler;

/**
 * OpenAI-compatible Chat Completions (2.4+): OpenAI, Ollama, vLLM and
 * Gemini's OpenAI endpoint (provider openai | ollama | vllm | gemini-openai).
 * Always streamed, usage requested with stream_options.include_usage.
 */
class OpenAiChatModel extends HttpChatModel {

    public function getProvider(): string {
        return $this->props->provider;
    }

    public function maxToolNameLength(): int {
        return 64;
    }

    protected function url(): string {
        return $this->props->baseUrl . '/chat/completions';
    }

    protected function headers(): array {
        $headers = ['Accept' => 'text/event-stream'];
        if ($this->props->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->props->apiKey;
        }
        return $headers;
    }

    protected function body(ChatRequest $request): array {
        return OpenAiWire::body($request, $this->props);
    }

    protected function newAssembler(ChatRequest $request): StreamAssembler {
        return new OpenAiStreamAssembler($request->options->model ?? $this->props->model);
    }
}
