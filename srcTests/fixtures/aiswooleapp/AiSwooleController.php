<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiswooleapp;

use dev\winterframework\ai\chat\ChatClient;
use dev\winterframework\ai\chat\event\ChatEvent;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\tool\CallableToolCallback;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\http\StreamingResponseEntity;
use dev\winterframework\web\sse\SseEmitter;

#[RestController]
class AiSwooleController {
    #[Autowired]
    private ChatClient $chat;

    /** Canned Messages API: a tool_use turn, then a text turn quoting the tool result. */
    #[PostMapping(path: '/fake/v1/messages')]
    public function messages(HttpRequest $request): ResponseEntity {
        if ($request->getFirstHeader('x-api-key') !== 'sk-swoole' || $request->getFirstHeader('anthropic-version') !== '2026-10-21') {
            return ResponseEntity::ok(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'bad key']])
                ->withStatusCode(401);
        }
        $body = json_decode($request->getRawBody(), true);
        $last = end($body['messages']);
        $content = $last['content'][0] ?? [];
        if (($content['type'] ?? '') === 'tool_result') {
            $replayed = $body['messages'][1]['content'][0] ?? [];
            $events = self::text('pong: ' . $content['content'] . ' after ' . count($body['messages']) . ' messages, '
                . ($replayed === ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'] ? 'thinking replayed' : 'thinking lost'));
        } elseif (str_contains($content['text'] ?? '', 'fail')) {
            return ResponseEntity::ok(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'quota of app']])
                ->withStatusCode(429);
        } else {
            $events = [
                ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 7, 'output_tokens' => 1]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'ping_tool', 'input' => []]],
                ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"n": 3}']],
                ['type' => 'content_block_stop', 'index' => 1],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 9]],
                ['type' => 'message_stop'],
            ];
        }
        $sse = '';
        foreach ($events as $e) {
            $sse .= 'event: ' . $e['type'] . "\ndata: " . json_encode($e) . "\n\n";
        }
        return ResponseEntity::ok($sse)->withContentType('text/event-stream');
    }

    #[GetMapping(path: '/ai/ping')]
    public function ping(#[RequestParam] string $q): array {
        $tool = new CallableToolCallback('ping.tool', 'Ping', ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]],
            fn(array $args) => 'n=' . $args['n']);
        $events = [];
        $result = $this->chat->prompt($q)->tools($tool)->streamTo(function (ChatEvent $e) use (&$events): void {
            $events[] = $e->type();
        });
        return [
            'status' => $result->status->value,
            'text' => $result->text(),
            'events' => $events,
            'code' => $result->error?->getAiCode(),
            'pid' => getmypid(),
        ];
    }

    /** The chat-client docs example, verbatim apart from the route. */
    #[GetMapping(path: '/ai/sse')]
    public function sse(#[RequestParam] string $q): StreamingResponseEntity {
        return StreamingResponseEntity::sse(function (SseEmitter $sse) use ($q) {
            $this->chat->prompt($q)->tools('ping.*')->cancel($sse->getCancellationToken())->streamTo(
                fn(ChatEvent $e) => $sse->event($e->type(), $e->toArray())
            );
        });
    }

    private static function text(string $text): array {
        return [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 11, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 4]],
            ['type' => 'message_stop'],
        ];
    }
}
