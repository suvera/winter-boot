<?php
declare(strict_types=1);

namespace dev\winterframework\test\ai;

use Closure;
use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\Usage;
use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\AiError;
use dev\winterframework\util\concurrent\CancellationToken;

/**
 * A scripted ChatModel for tests (2.4+): each call returns the next turn
 * (a ChatResponse, or a closure that builds one from the request) and
 * records the request. Register it as a ChatModel #[Bean] (or a
 * #[TestBean]) and the framework ChatClient uses it.
 *
 * ```php
 * $model = new FakeChatModel(
 *     FakeChatModel::toolCall('order_status', ['id' => 42]),
 *     FakeChatModel::text('Order 42 ships tomorrow.'),
 * );
 * ```
 */
final class FakeChatModel implements ChatModel {
    /** @var list<ChatResponse|Closure(ChatRequest): ChatResponse> */
    private array $turns;
    /** @var list<ChatRequest> */
    private array $requests = [];

    public function __construct(ChatResponse|Closure ...$turns) {
        $this->turns = array_values($turns);
    }

    public static function text(string $text, int $inputTokens = 10, int $outputTokens = 5): ChatResponse {
        return new ChatResponse(Message::assistant($text), FinishReason::Stop, new Usage($inputTokens, $outputTokens), 'fake-model');
    }

    public static function toolCall(string $name, array $arguments, string $id = 'call_1', string $text = ''): ChatResponse {
        $parts = $text !== '' ? [new TextPart($text)] : [];
        $parts[] = new ToolCallPart($id, $name, $arguments);
        return new ChatResponse(new Message(Role::Assistant, $parts), FinishReason::ToolCalls, new Usage(10, 5), 'fake-model');
    }

    public function then(ChatResponse|Closure ...$turns): self {
        array_push($this->turns, ...$turns);
        return $this;
    }

    public function stream(ChatRequest $request, callable $onText, ?CancellationToken $cancel = null): ChatResponse {
        $this->requests[] = $request;
        if ($cancel !== null && $cancel->isCancelled()) {
            return new ChatResponse(new Message(Role::Assistant, []), FinishReason::Cancelled, new Usage(), 'fake-model');
        }
        $turn = array_shift($this->turns);
        if ($turn === null) {
            throw new WinterLogicException('FakeChatModel has no scripted turn left')
                ->withWinterErrorCode(AiError::INVALID_USE);
        }
        $response = $turn instanceof Closure ? $turn($request) : $turn;
        if ($response->text() !== '') {
            $onText($response->text());
        }
        return $response;
    }

    /** @return list<ChatRequest> */
    public function getRequests(): array {
        return $this->requests;
    }

    public function remaining(): int {
        return count($this->turns);
    }

    public function getProvider(): string {
        return 'fake';
    }

    public function getDefaultModel(): string {
        return 'fake-model';
    }

    public function maxToolNameLength(): int {
        return 64;
    }
}
