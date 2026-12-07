<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\anthropic;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\ProviderPart;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\ToolResultPart;
use dev\winterframework\ai\provider\WireSupport;

/** Pure: builds the Messages API request body. */
final class AnthropicWire {
    private function __construct() {
    }

    public static function body(ChatRequest $request, AiProperties $props): array {
        $model = $request->options->model ?? $props->model;
        $system = $request->system !== null && $request->system !== '' ? [$request->system] : [];
        $messages = [];
        foreach ($request->messages as $m) {
            if ($m->role === Role::System) {
                $system[] = $m->text();
                continue;
            }
            $converted = self::message($m, $model);
            if ($converted !== null) {
                $messages[] = $converted;
            }
        }
        $body = [
            'model' => $model,
            'max_tokens' => $request->options->maxTokens ?? $props->maxTokens,
            'stream' => true,
        ];
        if ($system !== []) {
            $body['system'] = implode("\n\n", $system);
        }
        $body['messages'] = $messages;
        if ($request->tools !== []) {
            $body['tools'] = [];
            foreach ($request->tools as $t) {
                $body['tools'][] = [
                    'name' => $t->name,
                    'description' => $t->description,
                    'input_schema' => WireSupport::schema($t->inputSchema),
                ];
            }
        }
        $effort = $request->options->effort ?? $props->effort;
        if ($effort !== '') {
            $body['output_config'] = ['effort' => $effort];
        }
        return $body;
    }

    private static function message(Message $m, string $model): ?array {
        $content = [];
        foreach ($m->parts as $p) {
            if ($p instanceof TextPart) {
                if ($p->text !== '') {
                    $content[] = ['type' => 'text', 'text' => $p->text];
                }
            } elseif ($p instanceof ToolCallPart) {
                $content[] = [
                    'type' => 'tool_use',
                    'id' => $p->id,
                    'name' => $p->name,
                    'input' => WireSupport::replayArguments($p->rawArguments, $p->arguments),
                ];
            } elseif ($p instanceof ToolResultPart) {
                $content[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $p->callId,
                    'content' => $p->text !== '' ? $p->text : '(no output)',
                    'is_error' => $p->isError,
                ];
            } elseif ($p instanceof ProviderPart && $p->matches('anthropic', $model)) {
                $content[] = $p->block;
            }
        }
        if ($content === []) {
            return null;
        }
        return ['role' => $m->role === Role::Assistant ? 'assistant' : 'user', 'content' => $content];
    }
}
