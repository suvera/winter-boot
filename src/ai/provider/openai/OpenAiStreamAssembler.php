<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\openai;

use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\Usage;
use dev\winterframework\ai\exception\AiProviderException;
use dev\winterframework\ai\provider\ProviderErrors;
use dev\winterframework\ai\provider\StreamAssembler;
use dev\winterframework\web\sse\SseEvent;

/**
 * Chat Completions chunks to one ChatResponse: choices[0].delta.content
 * (text), delta.tool_calls[] (per-index buffers: id and name from the
 * first fragment, arguments concatenated), finish_reason, the final usage
 * chunk, and an in-stream {"error": ...} object. The stream ends at
 * `data: [DONE]`; a stream that closes after a finish_reason is complete too.
 */
final class OpenAiStreamAssembler extends StreamAssembler {
    private string $text = '';
    /** @var array<int, array{id: string, name: string, json: string, overflow: bool}> */
    private array $calls = [];
    private ?string $finishReason = null;
    private bool $refused = false;
    private int $inputTokens = 0;
    private int $outputTokens = 0;

    public function __construct(private readonly string $model) {
    }

    public function accept(mixed $item, callable $onText): bool {
        if (!$item instanceof SseEvent) {
            return true;
        }
        try {
            $data = json_decode($item->data, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->failure = AiProviderException::of(AiProviderException::ERROR);
            return false;
        }
        if (!is_array($data)) {
            return true;
        }
        if (isset($data['error'])) {
            [$type, $code, $message] = ProviderErrors::fromErrorObject($data['error']);
            $this->failure = ProviderErrors::map(0, $type, $code, $message);
            return false;
        }
        $usage = $data['usage'] ?? null;
        if (is_array($usage)) {
            $this->inputTokens = (int)($usage['prompt_tokens'] ?? 0);
            $this->outputTokens = (int)($usage['completion_tokens'] ?? 0);
        }
        $choice = $data['choices'][0] ?? null;
        if (!is_array($choice)) {
            return true;
        }
        $delta = $choice['delta'] ?? [];
        if (is_array($delta)) {
            if (is_string($delta['refusal'] ?? null) && $delta['refusal'] !== '') {
                $this->refused = true;
            }
            foreach (is_array($delta['tool_calls'] ?? null) ? $delta['tool_calls'] : [] as $tc) {
                $this->toolFragment($tc);
            }
            if (is_string($delta['content'] ?? null)) {
                $this->text .= $delta['content'];
                if (!$this->text($delta['content'], $onText)) {
                    return false;
                }
            }
        }
        if (is_string($choice['finish_reason'] ?? null)) {
            $this->finishReason = $choice['finish_reason'];
            $this->complete = true;
        }
        return true;
    }

    private function toolFragment(mixed $tc): void {
        if (!is_array($tc)) {
            return;
        }
        $index = is_int($tc['index'] ?? null) ? $tc['index'] : count($this->calls);
        $this->calls[$index] ??= ['id' => '', 'name' => '', 'json' => '', 'overflow' => false];
        $c = &$this->calls[$index];
        if (is_string($tc['id'] ?? null) && $c['id'] === '') {
            $c['id'] = $tc['id'];
        }
        $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
        if (is_string($fn['name'] ?? null) && $c['name'] === '') {
            $c['name'] = $fn['name'];
        }
        if (is_string($fn['arguments'] ?? null) && !$c['overflow']) {
            $c['json'] .= $fn['arguments'];
            if (strlen($c['json']) > self::MAX_TOOL_INPUT_BYTES) {
                $c['overflow'] = true;
                $c['json'] = '';
            }
        }
    }

    public function response(bool $cancelled): ChatResponse {
        $parts = [];
        if ($this->text !== '') {
            $parts[] = new TextPart($this->text);
        }
        ksort($this->calls);
        foreach ($this->calls as $i => $c) {
            $parts[] = new ToolCallPart($c['id'] !== '' ? $c['id'] : 'call_' . $i, $c['name'],
                self::decodeArguments($c['json'], $c['overflow']), $c['overflow'] ? null : $c['json']);
        }
        $finish = match (true) {
            $cancelled => FinishReason::Cancelled,
            $this->refused => FinishReason::Refusal,
            default => match ($this->finishReason) {
                'stop' => FinishReason::Stop,
                'tool_calls', 'function_call' => FinishReason::ToolCalls,
                'length' => FinishReason::MaxTokens,
                'content_filter' => FinishReason::Refusal,
                default => FinishReason::Other,
            },
        };
        if ($finish === FinishReason::Stop && $this->calls !== []) {
            // Some servers answer "stop" with tool calls in the turn.
            $finish = FinishReason::ToolCalls;
        }
        return new ChatResponse(
            new Message(Role::Assistant, $parts),
            $finish,
            new Usage($this->inputTokens, $this->outputTokens),
            $this->model,
        );
    }
}
