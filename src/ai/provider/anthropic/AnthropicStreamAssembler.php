<?php
declare(strict_types=1);

namespace dev\winterframework\ai\provider\anthropic;

use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\ProviderPart;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\Usage;
use dev\winterframework\ai\exception\AiProviderException;
use dev\winterframework\ai\provider\ProviderErrors;
use dev\winterframework\ai\provider\StreamAssembler;
use dev\winterframework\web\sse\SseEvent;

/**
 * Messages API stream events to one ChatResponse: message_start (usage),
 * content_block_start/delta/stop (text, tool_use with input_json_delta,
 * thinking with thinking/signature deltas, any other block kept verbatim),
 * message_delta (stop reason, usage), message_stop (end), ping, error.
 * Blocks keep their index order, so thinking blocks are replayed exactly
 * where the model put them.
 */
final class AnthropicStreamAssembler extends StreamAssembler {
    /** @var array<int, array> */
    private array $blocks = [];
    private ?string $stopReason = null;
    private ?string $category = null;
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
        $type = is_string($data['type'] ?? null) ? $data['type'] : $item->event;
        switch ($type) {
            case 'message_start':
                $usage = $data['message']['usage'] ?? [];
                if (is_array($usage)) {
                    $this->inputTokens = self::inputTokens($usage);
                    $this->outputTokens = (int)($usage['output_tokens'] ?? 0);
                }
                return true;
            case 'content_block_start':
                return $this->start($data);
            case 'content_block_delta':
                return $this->delta($data, $onText);
            case 'message_delta':
                $delta = $data['delta'] ?? [];
                if (is_array($delta) && is_string($delta['stop_reason'] ?? null)) {
                    $this->stopReason = $delta['stop_reason'];
                }
                $details = is_array($delta) ? ($delta['stop_details'] ?? ($data['stop_details'] ?? null)) : null;
                if (is_array($details) && is_string($details['category'] ?? null)) {
                    $this->category = preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $details['category']) ? $details['category'] : null;
                }
                $usage = $data['usage'] ?? [];
                if (is_array($usage)) {
                    if (isset($usage['output_tokens'])) {
                        $this->outputTokens = (int)$usage['output_tokens'];
                    }
                    if (isset($usage['input_tokens'])) {
                        $this->inputTokens = self::inputTokens($usage);
                    }
                }
                return true;
            case 'message_stop':
                $this->complete = true;
                return false;
            case 'error':
                [$errType, $errCode, $message] = ProviderErrors::fromErrorObject($data['error'] ?? null);
                $this->failure = ProviderErrors::map(0, $errType, $errCode, $message);
                return false;
            default:
                // ping and event types added later
                return true;
        }
    }

    private function start(array $data): bool {
        $index = $data['index'] ?? null;
        $block = $data['content_block'] ?? null;
        if (!is_int($index) || !is_array($block)) {
            return true;
        }
        $this->blocks[$index] = match ($block['type'] ?? null) {
            'text' => ['kind' => 'text', 'text' => is_string($block['text'] ?? null) ? $block['text'] : ''],
            'tool_use' => [
                'kind' => 'tool',
                'id' => (string)($block['id'] ?? ''),
                'name' => (string)($block['name'] ?? ''),
                'json' => '',
                'overflow' => false,
            ],
            'thinking' => [
                'kind' => 'thinking',
                'block' => $block,
                'thinking' => is_string($block['thinking'] ?? null) ? $block['thinking'] : '',
                'signature' => is_string($block['signature'] ?? null) ? $block['signature'] : '',
            ],
            default => ['kind' => 'raw', 'block' => $block],
        };
        return true;
    }

    private function delta(array $data, callable $onText): bool {
        $index = $data['index'] ?? null;
        $delta = $data['delta'] ?? null;
        if (!is_int($index) || !is_array($delta) || !isset($this->blocks[$index])) {
            return true;
        }
        $b = &$this->blocks[$index];
        switch ($delta['type'] ?? null) {
            case 'text_delta':
                $text = is_string($delta['text'] ?? null) ? $delta['text'] : '';
                if ($b['kind'] === 'text') {
                    $b['text'] .= $text;
                }
                return $this->text($text, $onText);
            case 'input_json_delta':
                if ($b['kind'] === 'tool' && !$b['overflow']) {
                    $b['json'] .= is_string($delta['partial_json'] ?? null) ? $delta['partial_json'] : '';
                    if (strlen($b['json']) > self::MAX_TOOL_INPUT_BYTES) {
                        // The call fails as "invalid JSON arguments"; the tool never runs.
                        $b['overflow'] = true;
                        $b['json'] = '';
                    }
                }
                return true;
            case 'thinking_delta':
                if ($b['kind'] === 'thinking') {
                    $b['thinking'] .= is_string($delta['thinking'] ?? null) ? $delta['thinking'] : '';
                }
                return true;
            case 'signature_delta':
                if ($b['kind'] === 'thinking') {
                    $b['signature'] .= is_string($delta['signature'] ?? null) ? $delta['signature'] : '';
                }
                return true;
            default:
                return true;
        }
    }

    public function response(bool $cancelled): ChatResponse {
        ksort($this->blocks);
        $parts = [];
        foreach ($this->blocks as $b) {
            $parts[] = match ($b['kind']) {
                'text' => new TextPart($b['text']),
                'tool' => new ToolCallPart($b['id'], $b['name'], self::decodeArguments($b['json'], $b['overflow']),
                    $b['overflow'] ? null : $b['json']),
                'thinking' => new ProviderPart('anthropic', $this->model,
                    array_replace($b['block'], ['thinking' => $b['thinking'], 'signature' => $b['signature']])),
                default => new ProviderPart('anthropic', $this->model, $b['block']),
            };
        }
        $finish = $cancelled ? FinishReason::Cancelled : match ($this->stopReason) {
            'end_turn', 'stop_sequence' => FinishReason::Stop,
            'tool_use' => FinishReason::ToolCalls,
            'max_tokens', 'model_context_window_exceeded' => FinishReason::MaxTokens,
            'refusal' => FinishReason::Refusal,
            default => FinishReason::Other,
        };
        return new ChatResponse(
            new Message(Role::Assistant, $parts),
            $finish,
            new Usage($this->inputTokens, $this->outputTokens),
            $this->model,
            $finish === FinishReason::Refusal ? $this->category : null,
        );
    }

    private static function inputTokens(array $usage): int {
        return (int)($usage['input_tokens'] ?? 0)
            + (int)($usage['cache_creation_input_tokens'] ?? 0)
            + (int)($usage['cache_read_input_tokens'] ?? 0);
    }
}
