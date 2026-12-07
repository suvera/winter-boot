<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\openai;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\provider\WireSupport;

/** Pure: builds the Chat Completions request body. */
final class OpenAiWire {
    private function __construct() {
    }

    public static function body(ChatRequest $request, AiProperties $props): array {
        $messages = [];
        if ($request->system !== null && $request->system !== '') {
            $messages[] = ['role' => 'system', 'content' => $request->system];
        }
        foreach ($request->messages as $m) {
            switch ($m->role) {
                case Role::System:
                    $messages[] = ['role' => 'system', 'content' => $m->text()];
                    break;
                case Role::User:
                    $messages[] = ['role' => 'user', 'content' => $m->text()];
                    break;
                case Role::Assistant:
                    $out = ['role' => 'assistant', 'content' => $m->text() !== '' ? $m->text() : null];
                    $calls = $m->toolCalls();
                    if ($calls !== []) {
                        $out['tool_calls'] = array_map(static fn(ToolCallPart $c): array => [
                            'id' => $c->id,
                            'type' => 'function',
                            'function' => [
                                'name' => $c->name,
                                'arguments' => json_encode(WireSupport::replayArguments($c->rawArguments, $c->arguments),
                                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                            ],
                        ], $calls);
                    }
                    $messages[] = $out;
                    break;
                case Role::Tool:
                    foreach ($m->toolResults() as $r) {
                        $messages[] = ['role' => 'tool', 'tool_call_id' => $r->callId,
                            'content' => $r->text !== '' ? $r->text : '(no output)'];
                    }
                    break;
            }
        }
        $body = [
            'model' => $request->options->model ?? $props->model,
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            'messages' => $messages,
        ];
        $max = $request->options->maxTokens ?? $props->maxTokens;
        $body[$props->provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = $max;
        if ($request->tools !== []) {
            $body['tools'] = [];
            foreach ($request->tools as $t) {
                $body['tools'][] = ['type' => 'function', 'function' => [
                    'name' => $t->name,
                    'description' => $t->description,
                    'parameters' => WireSupport::schema($t->inputSchema),
                ]];
            }
        }
        return $body;
    }
}
