<?php
declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\actuator\ActuatorEndPoints;
use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\ChatClient;
use dev\winterframework\ai\chat\ChatOptions;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\event\ChatEvent;
use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\ProviderPart;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\RunStatus;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\provider\openai\OpenAiWire;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\ToolResultPart;
use dev\winterframework\ai\chat\ToolSpec;
use dev\winterframework\ai\chat\Usage;
use dev\winterframework\ai\exception\AiAuthenticationException;
use dev\winterframework\ai\exception\AiConfigurationException;
use dev\winterframework\ai\exception\AiContextLengthException;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\exception\AiOverloadedException;
use dev\winterframework\ai\exception\AiProviderException;
use dev\winterframework\ai\exception\AiRateLimitedException;
use dev\winterframework\ai\exception\AiRefusalException;
use dev\winterframework\ai\exception\BudgetExceededException;
use dev\winterframework\ai\exception\MaxIterationsExceededException;
use dev\winterframework\ai\exception\RunCancelledException;
use dev\winterframework\ai\exception\ToolBindingException;
use dev\winterframework\ai\provider\anthropic\AnthropicChatModel;
use dev\winterframework\ai\provider\anthropic\AnthropicWire;
use dev\winterframework\ai\provider\openai\OpenAiChatModel;
use dev\winterframework\ai\provider\ProviderErrors;
use dev\winterframework\ai\runtime\AgentRuntime;
use dev\winterframework\ai\tool\CallableToolCallback;
use dev\winterframework\ai\tool\ToolNameMapper;
use dev\winterframework\core\context\WinterPropertyContext;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\AiError;
use dev\winterframework\exception\code\ErrorCodeSettings;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\test\ai\FakeChatModel;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestClientTimeoutException;
use dev\winterframework\web\client\RestTemplate;
use winterBootTests\fixtures\aiapp\AiApp;
use winterBootTests\Support\AppBoot;
use winterBootTests\Support\AssertionFailed;
use winterBootTests\Support\ScriptedStreamTransport;
use winterBootTests\Support\TestCase;

/** winter.ai (doc 13 slice A1, 2.4+): chat models, provider streams and the tool loop. */
final class AiTest extends TestCase {

    private const SECRET = 'SECRET-PROMPT-TEXT';

    private static function sse(array $events): string {
        $out = '';
        foreach ($events as $e) {
            $out .= 'event: ' . $e['type'] . "\ndata: " . json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        }
        return $out;
    }

    private static function anthropicToolTurn(): string {
        return self::sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => 'claude-opus-5-5',
                'usage' => ['input_tokens' => 12, 'cache_read_input_tokens' => 3, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'c2lnLTE=']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'ping'],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Héllo 👋 ']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'world']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'order_status', 'input' => []]],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"id": 4']],
            ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '2, "note": "é"}']],
            ['type' => 'content_block_stop', 'index' => 2],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 40]],
            ['type' => 'message_stop'],
        ]);
    }

    private static function anthropicText(string $text): string {
        return self::sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 3]],
            ['type' => 'message_stop'],
        ]);
    }

    /** @param list<int> $sleeps */
    private static function anthropic(ScriptedStreamTransport $t, ?array &$sleeps = null, int $retries = 2): AnthropicChatModel {
        $sleeps = [];
        $retry = RetryTemplate::create();
        $retry->setExecutor(new RetryExecutor(function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        }));
        return new AnthropicChatModel(
            new AiProperties(model: 'claude-opus-5-5', apiKey: 'sk-test-key', maxRetries: $retries),
            new RestTemplate($t, 5.0, 1.0),
            $retry
        );
    }

    private static function request(string $text = 'hi', array $tools = []): ChatRequest {
        return new ChatRequest([Message::user($text)], null, $tools);
    }

    public function testAnthropicStreamSplitAnywhereBuildsTheTurn(): void {
        foreach ([1, 3, 7, 64, 100000] as $chunk) {
            $t = new ScriptedStreamTransport([['body' => self::anthropicToolTurn(), 'chunk' => $chunk]]);
            $text = '';
            $r = self::anthropic($t)->stream(self::request(), function (string $s) use (&$text): void {
                $text .= $s;
            });
            $this->assertSame('Héllo 👋 world', $text, "chunk $chunk");
            $this->assertSame(FinishReason::ToolCalls, $r->finishReason);
            $this->assertSame(15, $r->usage->inputTokens);
            $this->assertSame(40, $r->usage->outputTokens);
            [$thinking, $textPart, $call] = $r->message->parts;
            $this->assertTrue($thinking instanceof ProviderPart);
            $this->assertSame(['type' => 'thinking', 'thinking' => '', 'signature' => 'c2lnLTE='], $thinking->block);
            $this->assertSame('Héllo 👋 world', $textPart->text);
            $this->assertSame(['id' => 42, 'note' => 'é'], $call->arguments);
            $this->assertSame('order_status', $call->name);
        }
        $req = $t->requests[0];
        $this->assertSame('https://api.anthropic.com/v1/messages', $req->url);
        $this->assertSame('sk-test-key', $req->headers['x-api-key']);
        $this->assertSame('2026-10-21', $req->headers['anthropic-version']);
        $body = $t->body(0);
        $this->assertSame(true, $body['stream']);
        $this->assertSame(16000, $body['max_tokens']);
        $this->assertFalse(isset($body['temperature']) || isset($body['thinking']));
    }

    public function testAnthropicBodyReplaysThinkingOnlyToTheSameModel(): void {
        $history = [
            Message::user('q'),
            new Message(Role::Assistant, [
                new ProviderPart('anthropic', 'claude-opus-5-5', ['type' => 'thinking', 'thinking' => '', 'signature' => 'S1']),
                new ProviderPart('anthropic', 'claude-sonnet-5-5', ['type' => 'thinking', 'thinking' => '', 'signature' => 'OTHER']),
                new ProviderPart('openai', 'claude-opus-5-5', ['type' => 'x']),
                new TextPart('checking'),
                new ToolCallPart('t1', 'order_status', []),
            ]),
            new Message(Role::Tool, [new ToolResultPart('t1', 'order_status', 'shipped'), new ToolResultPart('t2', 'x', 'boom', true)]),
        ];
        $props = new AiProperties(model: 'claude-opus-5-5', apiKey: 'k', effort: 'high');
        $body = AnthropicWire::body(new ChatRequest($history, 'Be brief.',
            [new ToolSpec('order_status', 'Status', ['type' => 'object', 'properties' => []])]), $props);
        $json = json_decode(json_encode($body), false);
        $this->assertSame('Be brief.', $body['system']);
        $this->assertSame(['effort' => 'high'], $body['output_config']);
        $assistant = $body['messages'][1]['content'];
        $this->assertSame(['type' => 'thinking', 'thinking' => '', 'signature' => 'S1'], $assistant[0]);
        $this->assertSame(['type' => 'text', 'text' => 'checking'], $assistant[1]);
        $this->assertSame('tool_use', $assistant[2]['type']);
        $this->assertSame(3, count($assistant));
        $this->assertTrue($json->messages[1]->content[2]->input instanceof \stdClass, 'empty input is an object');
        $this->assertTrue($json->tools[0]->input_schema->properties instanceof \stdClass, 'empty properties is an object');
        $this->assertSame('user', $body['messages'][2]['role']);
        $this->assertSame(['type' => 'tool_result', 'tool_use_id' => 't2', 'content' => 'boom', 'is_error' => true],
            $body['messages'][2]['content'][1]);
    }

    public function testOpenAiStreamAccumulatesToolCallFragments(): void {
        $chunks = [
            ['id' => 'c1', 'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'Hi ']]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_a', 'type' => 'function',
                'function' => ['name' => 'order_status', 'arguments' => '']]]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '{"id":']]]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 1, 'id' => 'call_b',
                'function' => ['name' => 'x', 'arguments' => '{bad']]]]]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '7}']]]]]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'tool_calls']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 4]],
        ];
        $body = '';
        foreach ($chunks as $c) {
            $body .= 'data: ' . json_encode($c) . "\n\n";
        }
        $body .= "data: [DONE]\n\n";
        $t = new ScriptedStreamTransport([['body' => $body, 'chunk' => 5]]);
        $model = new OpenAiChatModel(new AiProperties(provider: 'openai', model: 'gpt-x', apiKey: 'sk-o',
            baseUrl: 'https://api.openai.com/v1'), new RestTemplate($t, 5.0, 1.0));
        $r = $model->stream(self::request('q', [new ToolSpec('order_status', 'S', ['type' => 'object'])]), fn() => null);
        $this->assertSame(FinishReason::ToolCalls, $r->finishReason);
        $this->assertSame('Hi ', $r->text());
        $calls = $r->toolCalls();
        $this->assertSame(['call_a', 'order_status', ['id' => 7]], [$calls[0]->id, $calls[0]->name, $calls[0]->arguments]);
        $this->assertSame(null, $calls[1]->arguments, 'invalid JSON arguments');
        $this->assertSame([9, 4], [$r->usage->inputTokens, $r->usage->outputTokens]);
        $this->assertSame('https://api.openai.com/v1/chat/completions', $t->requests[0]->url);
        $this->assertSame('Bearer sk-o', $t->requests[0]->headers['Authorization']);
        $sent = $t->body(0);
        $this->assertSame(16000, $sent['max_completion_tokens']);
        $this->assertSame(['include_usage' => true], $sent['stream_options']);
        $this->assertSame('function', $sent['tools'][0]['type']);
    }

    public function testProviderErrorsMapWithoutKeepingProviderText(): void {
        $cases = [
            [429, 'rate_limit_error', AiRateLimitedException::class, 503, 'WINTER-AI-0001'],
            [529, 'overloaded_error', AiOverloadedException::class, 503, 'WINTER-AI-0002'],
            [503, 'api_error', AiProviderException::class, 503, 'WINTER-AI-0003'],
            [500, 'api_error', AiProviderException::class, 500, 'WINTER-AI-0004'],
            [401, 'authentication_error', AiAuthenticationException::class, 500, 'WINTER-AI-0012'],
            [400, 'invalid_request_error', AiContextLengthException::class, 500, 'WINTER-AI-0011'],
        ];
        foreach ($cases as [$status, $type, $class, $httpStatus, $code]) {
            $body = json_encode(['type' => 'error', 'error' => ['type' => $type,
                'message' => 'prompt is too long: ' . self::SECRET]]);
            $t = new ScriptedStreamTransport([['status' => $status, 'body' => $body, 'headers' => []]]);
            try {
                self::anthropic($t, $sleeps, 0)->stream(self::request(), fn() => null);
                throw new AssertionFailed("no exception for $status");
            } catch (AiException $e) {
                $this->assertTrue($e instanceof $class, "$status -> " . $e::class);
                $this->assertSame($httpStatus, $e->getStatus()->getValue());
                $this->assertSame($code, $e->getWinterErrorCode()->value);
                $this->assertFalse(str_contains($e->getMessage(), self::SECRET));
                $this->assertFalse(str_contains((string)$e->getPrevious()?->getMessage(), self::SECRET));
            }
        }
        $quota = ProviderErrors::map(429, 'insufficient_quota', 'insufficient_quota');
        $this->assertSame('quota', $quota->getAiCode());
        $this->assertSame('context_length', ProviderErrors::map(400, 'invalid_request_error', 'context_length_exceeded')->getAiCode());
    }

    public function testRetriesOnlyBeforeAnyTextReachedTheCaller(): void {
        $limited = json_encode(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'slow down']]);
        $t = new ScriptedStreamTransport([
            ['status' => 429, 'body' => $limited, 'headers' => ['retry-after' => ['3']]],
            ['before' => new RestClientException('connect refused')],
            ['body' => self::anthropicText('ok')],
        ]);
        $r = self::anthropic($t, $sleeps)->stream(self::request(), fn() => null);
        $this->assertSame('ok', $r->text());
        $this->assertSame(3, count($t->requests));
        $this->assertTrue($sleeps[0] >= 3000, 'Retry-After of the provider honoured: ' . $sleeps[0]);

        // Text reached the caller, then the stream broke: never retried.
        $partial = substr(self::anthropicText('partial answer'), 0, strpos(self::anthropicText('partial answer'), 'content_block_stop'));
        foreach ([['body' => $partial], ['body' => $partial, 'after' => new RestClientTimeoutException('idle')]] as $broken) {
            $t = new ScriptedStreamTransport([$broken, ['body' => self::anthropicText('second')]]);
            $seen = '';
            try {
                self::anthropic($t)->stream(self::request(), function (string $s) use (&$seen): void {
                    $seen .= $s;
                });
                throw new AssertionFailed('no exception');
            } catch (AiProviderException $e) {
                $this->assertSame('stream_interrupted', $e->getAiCode());
                $this->assertSame('WINTER-AI-0005', $e->getWinterErrorCode()->value);
            }
            $this->assertSame(1, count($t->requests));
            $this->assertSame('partial answer', $seen);
        }

        // A mid-stream error event before any text is retried.
        $t = new ScriptedStreamTransport([
            ['body' => self::sse([['type' => 'message_start', 'message' => ['usage' => []]],
                ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'x']]])],
            ['body' => self::anthropicText('fine')],
        ]);
        $this->assertSame('fine', self::anthropic($t)->stream(self::request(), fn() => null)->text());
        $this->assertSame(2, count($t->requests));
    }

    public function testToolLoopRunsToolsInOrderAndReportsEvents(): void {
        $calls = [];
        $weather = new CallableToolCallback('weather.now', 'Weather',
            ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
            function (array $args) use (&$calls) {
                $calls[] = $args['city'];
                return ['city' => $args['city'], 'c' => 21];
            });
        $model = new FakeChatModel(
            new ChatResponse(new Message(Role::Assistant, [
                new ToolCallPart('a', 'weather_now', ['city' => 'Oslo']),
                new ToolCallPart('b', 'weather_now', ['city' => 7]),
                new ToolCallPart('c', 'nope<script>', []),
                new ToolCallPart('d', 'weather_now', null),
            ]), FinishReason::ToolCalls, new Usage(10, 5)),
            FakeChatModel::text('It is 21 in Oslo.'),
        );
        $events = [];
        $result = new ChatClient($model, new AiProperties(model: 'm'))->prompt('weather?')->tools($weather)
            ->streamTo(function (ChatEvent $e) use (&$events): void {
                $events[] = $e->type() . ($e->type() === 'tool.finished' ? ':' . $e->toArray()['outcome'] : '');
            });
        $this->assertSame(RunStatus::Completed, $result->status);
        $this->assertSame('It is 21 in Oslo.', $result->text());
        $this->assertSame(['Oslo'], $calls, 'invalid arguments never reach the tool');
        $this->assertSame(['run.started', 'usage', 'tool.started', 'tool.finished:ok', 'tool.started', 'tool.finished:tool_error',
            'tool.started', 'tool.finished:unknown_tool', 'tool.started', 'tool.finished:invalid_arguments',
            'text.delta', 'usage', 'run.finished'], $events);
        $results = $result->messages[2]->toolResults();
        $this->assertSame('{"city":"Oslo","c":21}', $results[0]->text);
        $this->assertTrue($results[1]->isError);
        $this->assertSame('unknown tool: (invalid name)', $results[2]->text);
        $this->assertSame('invalid JSON arguments', $results[3]->text);
        $this->assertSame(['weather_now'], array_map(fn($t) => $t->name, $model->getRequests()[0]->tools));
        $this->assertSame(2, $result->iterations);
        $this->assertSame(30, $result->usage->total());
    }

    public function testRefusedOrCutOffTurnsNeverRunTheirTools(): void {
        $ran = 0;
        $tool = new CallableToolCallback('t', 'T', ['type' => 'object'], function () use (&$ran) {
            $ran++;
            return 'x';
        });
        $refused = new ChatResponse(new Message(Role::Assistant, [new ToolCallPart('a', 't', [])]),
            FinishReason::Refusal, new Usage(), 'm', 'cyber');
        try {
            new ChatClient(new FakeChatModel($refused), new AiProperties(model: 'm'))->prompt('q')->tools($tool)->call();
            throw new AssertionFailed('no refusal');
        } catch (AiRefusalException $e) {
            $this->assertSame('cyber', $e->getCategory());
            $this->assertSame(422, $e->getStatus()->getValue());
        }
        $cut = new ChatResponse(new Message(Role::Assistant, [new ToolCallPart('a', 't', ['x' => 1])]),
            FinishReason::MaxTokens, new Usage());
        $r = new ChatClient(new FakeChatModel($cut), new AiProperties(model: 'm'))->prompt('q')->tools($tool)->call();
        $this->assertSame(RunStatus::Completed, $r->status);
        $this->assertSame(FinishReason::MaxTokens, $r->finishReason());
        $this->assertSame('not executed: the response was cut off', $r->messages[2]->toolResults()[0]->text);
        $this->assertSame(0, $ran);
    }

    public function testHistoryStaysReplayable(): void {
        // Thinking from an earlier run is not sent: its prefix may have changed.
        $model = new FakeChatModel(FakeChatModel::text('ok'));
        $prior = [Message::user('q0'), new Message(Role::Assistant, [
            new ProviderPart('anthropic', 'm', ['type' => 'thinking', 'thinking' => '', 'signature' => 'S']), new TextPart('a0')]),
            new Message(Role::Assistant, [new ProviderPart('anthropic', 'm', ['type' => 'redacted_thinking', 'data' => 'x'])])];
        new ChatClient($model, new AiProperties(model: 'm'))->prompt('q1')->messages(...$prior)->call();
        $sent = $model->getRequests()[0]->messages;
        $this->assertSame(3, count($sent), 'a thinking-only message is dropped');
        $this->assertSame([TextPart::class], array_map(fn($p) => $p::class, $sent[1]->parts));

        // A refused turn is not kept, so no tool_use is left unanswered.
        $refused = new ChatResponse(new Message(Role::Assistant, [new ToolCallPart('a', 't', [])]),
            FinishReason::Refusal, new Usage(), 'm', 'cyber');
        $tool = new CallableToolCallback('t', 'T', ['type' => 'object'], fn() => 'x');
        $r = new ChatClient(new FakeChatModel($refused), new AiProperties(model: 'm'))->prompt('q')->tools($tool)->streamTo(fn() => true);
        $this->assertSame(RunStatus::Failed, $r->status);
        $this->assertSame([Role::User], array_map(fn($m) => $m->role, $r->messages));

        // A turn cut by a cancel keeps its text only.
        $cut = new ChatResponse(new Message(Role::Assistant, [
            new ProviderPart('anthropic', 'm', ['type' => 'thinking', 'thinking' => 'half', 'signature' => '']),
            new TextPart('partial'), new ToolCallPart('a', 't', null)]), FinishReason::Cancelled, new Usage());
        $r = new ChatClient(new FakeChatModel($cut), new AiProperties(model: 'm'))->prompt('q')->tools($tool)->streamTo(fn() => true);
        $this->assertSame(RunStatus::Cancelled, $r->status);
        $this->assertSame(2, count($r->messages));
        $this->assertSame('partial', $r->messages[1]->text());
        $this->assertSame([TextPart::class], array_map(fn($p) => $p::class, $r->messages[1]->parts));

        // Tool input is replayed as the model sent it: a nested {} stays an object.
        $call = new ToolCallPart('c1', 'order_status', ['filter' => []], '{"filter": {}}');
        $history = [Message::user('q'), new Message(Role::Assistant, [$call]),
            new Message(Role::Tool, [new ToolResultPart('c1', 'order_status', 'x')])];
        $props = new AiProperties(model: 'm', apiKey: 'k');
        $a = json_encode(AnthropicWire::body(new ChatRequest($history), $props));
        $this->assertTrue(str_contains($a, '"input":{"filter":{}}'), $a);
        $o = json_encode(OpenAiWire::body(new ChatRequest($history), new AiProperties(provider: 'openai', model: 'm', apiKey: 'k')));
        $this->assertTrue(str_contains($o, '"arguments":"{\\"filter\\":{}}"'), $o);
    }

    public function testIterationAndTokenLimitsFailTheRun(): void {
        $tool = new CallableToolCallback('t', 'T', ['type' => 'object'], fn() => 'x');
        $loop = fn() => FakeChatModel::toolCall('t', []);
        $client = new ChatClient(new FakeChatModel($loop, $loop, $loop), new AiProperties(model: 'm'));
        $this->assertThrows(MaxIterationsExceededException::class,
            fn() => $client->prompt('q')->tools($tool)->maxIterations(2)->call());

        $client = new ChatClient(new FakeChatModel($loop, $loop, $loop), new AiProperties(model: 'm'));
        $events = [];
        $r = $client->prompt('q')->tools($tool)->maxRunTokens(20)->streamTo(function (ChatEvent $e) use (&$events) {
            $events[] = $e;
        });
        $this->assertSame(RunStatus::Failed, $r->status);
        $this->assertTrue($r->error instanceof BudgetExceededException);
        $this->assertSame(2, $r->iterations);
        $failed = end($events);
        $this->assertSame('run.failed', $failed->type());
        $this->assertSame(['code' => 'budget_exceeded', 'winterCode' => 'WINTER-AI-0030',
            'message' => 'The AI token budget of this request is exhausted'], $failed->toArray());
    }

    public function testToolsOfATurnWithoutAFollowUpCallNeverRun(): void {
        $ran = 0;
        $tool = new CallableToolCallback('t', 'T', ['type' => 'object'], function () use (&$ran) {
            $ran++;
            return 'x';
        });
        $loop = fn() => FakeChatModel::toolCall('t', []);

        // maxIterations(2): the second turn's tool call has no model call left to read its result.
        $r = new ChatClient(new FakeChatModel($loop, $loop, $loop), new AiProperties(model: 'm'))
            ->prompt('q')->tools($tool)->maxIterations(2)->streamTo(fn() => true);
        $this->assertTrue($r->error instanceof MaxIterationsExceededException);
        $this->assertSame(1, $ran, 'only the first turn ran its tool');
        $last = $r->messages[count($r->messages) - 1];
        $this->assertSame(Role::Tool, $last->role);
        $this->assertSame('not executed: maxIterations reached', $last->toolResults()[0]->text);
        $this->assertTrue($last->toolResults()[0]->isError);

        // maxRunTokens(20): 15 tokens per call, so the budget is spent by the second turn.
        $ran = 0;
        $r = new ChatClient(new FakeChatModel($loop, $loop, $loop), new AiProperties(model: 'm'))
            ->prompt('q')->tools($tool)->maxRunTokens(20)->streamTo(fn() => true);
        $this->assertTrue($r->error instanceof BudgetExceededException);
        $this->assertSame(1, $ran, 'only the first turn ran its tool');
        $this->assertSame('not executed: maxRunTokens reached', $r->messages[count($r->messages) - 1]->toolResults()[0]->text);
    }

    public function testOptionsAreCheckedLikeTheSetters(): void {
        $bad = [
            [new AiProperties(model: 'm'), new ChatOptions(maxTokens: 0)],
            [new AiProperties(model: 'm'), new ChatOptions(effort: 'huge')],
            [new AiProperties(provider: 'openai', model: 'm'), new ChatOptions(effort: 'high')],
        ];
        foreach ($bad as [$props, $options]) {
            $model = new FakeChatModel(FakeChatModel::text('ok'));
            try {
                new ChatClient($model, $props)->prompt('q')->options($options);
                throw new AssertionFailed('accepted ' . json_encode([$options->maxTokens, $options->effort]));
            } catch (WinterInvalidArgumentException $e) {
                $this->assertSame(AiError::INVALID_USE, $e->getWinterErrorCode());
            }
            $this->assertSame([], $model->getRequests(), 'nothing is sent');
        }

        $model = new FakeChatModel(FakeChatModel::text('ok'));
        new ChatClient($model, new AiProperties(model: 'm'))->prompt('q')
            ->options(new ChatOptions(model: 'm2', maxTokens: 5, effort: 'high'))->call();
        $sent = $model->getRequests()[0]->options;
        $this->assertSame(['m2', 5, 'high'], [$sent->model, $sent->maxTokens, $sent->effort]);
    }

    public function testSinkReturningFalseOrACancelledTokenCancels(): void {
        $client = new ChatClient(new FakeChatModel(FakeChatModel::toolCall('t', []), FakeChatModel::text('never')),
            new AiProperties(model: 'm'));
        $tool = new CallableToolCallback('t', 'T', ['type' => 'object'], fn() => 'x');
        $types = [];
        $r = $client->prompt('q')->tools($tool)->streamTo(function (ChatEvent $e) use (&$types) {
            $types[] = $e->type();
            return $e->type() !== 'usage';
        });
        $this->assertSame(RunStatus::Cancelled, $r->status);
        $this->assertSame('run.finished', end($types));
        $this->assertSame('not executed: the run was cancelled', $r->messages[2]->toolResults()[0]->text);

        $token = new CancellationToken();
        $token->cancel();
        $this->assertThrows(RunCancelledException::class,
            fn() => new ChatClient(new FakeChatModel(FakeChatModel::text('x')), new AiProperties(model: 'm'))
                ->prompt('q')->cancel($token)->call());
    }

    public function testToolBindingFailsClosed(): void {
        $client = new ChatClient(new FakeChatModel(FakeChatModel::text('x')), new AiProperties(model: 'm'));
        $this->assertThrows(ToolBindingException::class, fn() => $client->prompt('q')->tools('order.status')->call());
        $a = new CallableToolCallback('a.b', 'A', ['type' => 'object'], fn() => 'x');
        $b = new CallableToolCallback('a_b', 'B', ['type' => 'object'], fn() => 'y');
        $client = new ChatClient(new FakeChatModel(FakeChatModel::text('x')), new AiProperties(model: 'm'));
        $this->assertThrows(ToolBindingException::class, fn() => $client->prompt('q')->tools($a, $b)->call());

        $long = str_repeat('x', 100);
        $mapped = ToolNameMapper::map($long, 64);
        $this->assertSame(64, strlen($mapped));
        $this->assertSame(substr(hash('sha256', $long), 0, 8), substr($mapped, -8));
        $this->assertSame('order_status', ToolNameMapper::map('order.status', 128));
    }

    public function testToolOutputIsCappedAtAUtf8Boundary(): void {
        $capped = AgentRuntime::cap(str_repeat('é', 1000), 300);
        $this->assertTrue(strlen($capped) <= 300);
        $this->assertTrue(mb_check_encoding($capped, 'UTF-8'));
        $this->assertTrue(str_contains($capped, 'of 2000 bytes]'));
        $this->assertSame('short', AgentRuntime::cap('short', 300));
    }

    public function testConfigFailsClosedAndMasksTheKey(): void {
        $props = function (string $yml): WinterPropertyContext {
            $dir = sys_get_temp_dir() . '/wb-ai-' . bin2hex(random_bytes(4));
            mkdir($dir);
            file_put_contents($dir . '/application.yml', "winter:\n    ai:\n" . $yml);
            return new WinterPropertyContext([$dir]);
        };
        $ok = AiProperties::fromProperties($props("        model: claude-opus-5-5\n        apiKey: sk-1\n"
            . "        headers:\n            OpenAI-Project: p1\n        agent:\n            maxIterations: 4\n"));
        $this->assertSame(['claude-opus-5-5', 'https://api.anthropic.com', 4, ['OpenAI-Project' => 'p1']],
            [$ok->model, $ok->baseUrl, $ok->maxIterations, $ok->headers]);
        foreach ([
            "        model: m\n" => 'apiKey is required',
            "        provider: ollama\n" => 'model is required',
            "        provider: ollama\n        model: m\n        memory:\n            store: pdbc\n" => 'memory is not available',
            "        provider: ollama\n        model: m\n        agent:\n            maxParallelTools: 2\n" => 'maxParallelTools is not available',
            "        provider: ollama\n        model: m\n        temperature: 0.2\n" => 'temperature is not a known key',
            "        provider: ollama\n        model: m\n        effort: high\n" => 'anthropic only',
            "        provider: ollama\n        model: m\n        baseUrl: file:///etc/passwd\n" => 'http(s) URL',
            "        provider: ollama\n        model: m\n        baseUrl: http://u:p@host\n" => 'without credentials',
            "        provider: ollama\n        model: m\n        headers:\n            X-A: \"a\\r\\nX-B: b\"\n" => 'single-line',
            "        provider: bard\n        model: m\n" => 'provider must be one of',
        ] as $yml => $expected) {
            try {
                AiProperties::fromProperties($props($yml));
                throw new AssertionFailed('accepted: ' . $yml);
            } catch (AiConfigurationException $e) {
                $this->assertTrue(str_contains($e->getMessage(), $expected), $e->getMessage());
                $this->assertSame('WINTER-AI-0099', $e->getWinterErrorCode()->value);
            }
        }
        $this->assertFalse(AiProperties::fromProperties($props("        enabled: false\n"))->enabled, 'off needs nothing else');
        // An unresolved "$source.key" is never sent as the key.
        $this->assertThrows(AiConfigurationException::class,
            fn() => AiProperties::fromProperties($props("        model: m\n        apiKey: \"\$env.WB_AI_NOT_SET\"\n")));
        $this->assertThrows(AiConfigurationException::class,
            fn() => AiProperties::fromProperties($props("        model: m\n        apiKey: k\n        headers:\n            X-T: \"\$vault.t\"\n")));
        $this->assertThrows(AiConfigurationException::class,
            fn() => AiProperties::fromProperties($props("        enabled: false\n        memory:\n            store: pdbc\n")));
        $masked = ActuatorEndPoints::maskSensitive(['winter.ai.apiKey' => 'sk-1', 'winter.ai.headers.Authorization' => 'Bearer x',
            'winter.ai.model' => 'm']);
        $this->assertSame(ActuatorEndPoints::MASK, $masked['winter.ai.apiKey']);
        $this->assertSame(ActuatorEndPoints::MASK, $masked['winter.ai.headers.Authorization']);
        $this->assertSame('m', $masked['winter.ai.model']);
    }

    public function testRunFailedOmitsWinterCodeWhenCodesAreOff(): void {
        ErrorCodeSettings::configure(false, true);
        try {
            $e = new \dev\winterframework\ai\chat\event\RunFailed('busy', 'WINTER-AI-0001', 'm');
            $this->assertSame(['code' => 'busy', 'message' => 'm'], $e->toArray());
        } finally {
            ErrorCodeSettings::configure(true, true);
        }
    }

    public function testAppRunsMcpToolsThroughTheMcpPipeline(): void {
        $yml = "    ai:\n        provider: ollama\n        model: llama3\n";
        $get = fn(string $uri, array $h = []) => ['method' => 'GET', 'uri' => $uri, 'headers' => $h, 'ip' => '10.0.0.1'];
        $r = AppBoot::run(AiApp::class, $yml, [
            $get('/ai/chat?q=' . urlencode('call:order_status') . '&tools=' . urlencode('order.*')),
            $get('/ai/chat?q=' . urlencode('call:order_refund') . '&tools=' . urlencode('order.*')),
            $get('/ai/chat?q=' . urlencode('call:admin_report') . '&tools=' . urlencode('order.*,admin.report')),
            $get('/ai/chat?q=' . urlencode('call:admin_report') . '&tools=admin.report', ['X-Admin' => 'yes']),
            $get('/ai/call?q=hi&tools=nope'),
            $get('/ai/ratelimited'),
            $get('/ai/auth'),
            $get('/ai/beans'),
        ]);
        $this->assertSame('results: {"id":42,"status":"shipped"} [order_status,order_refund]', $r[0]['body']['text']);
        $this->assertTrue(in_array('tool.finished:ok', $r[0]['body']['events'], true));
        $this->assertSame(['order.status'], $r[0]['body']['seen'], 'the McpToolInterceptor saw the call');

        $this->assertSame('results: not permitted! [order_status,order_refund]', $r[1]['body']['text']);
        $this->assertTrue(in_array('tool.finished:denied', $r[1]['body']['events'], true));
        $this->assertSame(0, $r[1]['body']['refunds']);

        $this->assertSame('results: unknown tool: admin_report! [order_status,order_refund]', $r[2]['body']['text'],
            'a hidden tool is never offered nor run');
        $this->assertSame('results: "secret report" [admin_report]', $r[3]['body']['text']);

        $this->assertSame(500, $r[4]['status']);
        $this->assertSame('WINTER-WEB-0500', $r[4]['body']['code']);
        $this->assertSame(503, $r[5]['status']);
        $this->assertSame('WINTER-AI-0001', $r[5]['body']['code']);
        $this->assertSame(500, $r[6]['status']);
        $this->assertSame('WINTER-WEB-0500', $r[6]['body']['code']);
        $this->assertSame(['client' => true], $r[7]['body']);

        $none = AppBoot::run(AiApp::class, '', [$get('/ai/beans')]);
        $this->assertSame(['client' => false], $none[0]['body'], 'no winter.ai: no AI beans');

        $fail = AppBoot::failure(AiApp::class, $yml . "        runs:\n            store: pdbc\n");
        $this->assertSame('WINTER-AI-0099', $fail['code']);
    }
}
