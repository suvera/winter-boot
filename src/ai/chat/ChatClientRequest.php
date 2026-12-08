<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\event\ChatEvent;
use dev\winterframework\ai\runtime\AgentRuntime;
use dev\winterframework\ai\tool\ToolCallback;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\AiError;
use dev\winterframework\util\concurrent\CancellationToken;

/**
 * One run (2.4+): built fluently, then call() or streamTo() once. Not
 * shared between coroutines.
 */
final class ChatClientRequest {
    private ?string $system = null;
    /** @var list<Message> */
    private array $messages = [];
    /** @var list<string|ToolCallback> */
    private array $tools = [];
    private ?string $model = null;
    private ?int $maxTokens = null;
    private ?string $effort = null;
    private int $maxIterations;
    private int $maxRunTokens;
    private ?CancellationToken $cancel = null;
    private bool $used = false;

    /** @internal created by ChatClient::prompt() */
    public function __construct(private readonly AgentRuntime $runtime, private readonly AiProperties $props) {
        $this->maxIterations = $props->maxIterations;
        $this->maxRunTokens = $props->maxRunTokens;
    }

    public function system(string $text): static {
        $this->system = $text;
        return $this;
    }

    public function user(string $text): static {
        $this->messages[] = Message::user($text);
        return $this;
    }

    /** Earlier history (for example the messages() of a previous ChatResult), appended in order. */
    public function messages(Message ...$messages): static {
        array_push($this->messages, ...$messages);
        return $this;
    }

    /** #[McpTool] names, globs ("order_*") or classes, and ToolCallback instances. */
    public function tools(string|ToolCallback ...$sources): static {
        array_push($this->tools, ...$sources);
        return $this;
    }

    /** Checked like the single setters and winter.ai.effort: a bad value fails here, never at the provider. */
    public function options(ChatOptions $options): static {
        $maxTokens = $options->maxTokens !== null ? self::atLeast($options->maxTokens, 1, 'maxTokens') : null;
        if ($options->effort !== null) {
            if (!in_array($options->effort, AiProperties::EFFORTS, true)) {
                throw new WinterInvalidArgumentException('effort must be one of ' . implode(', ', AiProperties::EFFORTS))
                    ->withWinterErrorCode(AiError::INVALID_USE);
            }
            if ($this->props->provider !== 'anthropic') {
                throw new WinterInvalidArgumentException('effort is supported for provider anthropic only')
                    ->withWinterErrorCode(AiError::INVALID_USE);
            }
        }
        $this->model = $options->model ?? $this->model;
        $this->maxTokens = $maxTokens ?? $this->maxTokens;
        $this->effort = $options->effort ?? $this->effort;
        return $this;
    }

    public function model(string $model): static {
        $this->model = $model;
        return $this;
    }

    public function maxTokens(int $maxTokens): static {
        $this->maxTokens = self::atLeast($maxTokens, 1, 'maxTokens');
        return $this;
    }

    /** Model calls of the run, the first included. */
    public function maxIterations(int $n): static {
        $this->maxIterations = self::atLeast($n, 1, 'maxIterations');
        return $this;
    }

    /** Input plus output tokens of all model calls; 0 = no limit. */
    public function maxRunTokens(int $tokens): static {
        $this->maxRunTokens = self::atLeast($tokens, 0, 'maxRunTokens');
        return $this;
    }

    public function cancel(CancellationToken $token): static {
        $this->cancel = $token;
        return $this;
    }

    /**
     * Runs to the end. Throws the AiException of a failed run, and
     * RunCancelledException when cancelled.
     */
    public function call(): ChatResult {
        return $this->runtime->run($this->spec(), null, true);
    }

    /**
     * Runs to the end, giving every event to $sink as it happens (relay
     * them with `$sse->event($e->type(), $e->toArray())`). Returning false
     * from $sink cancels the run. A failed run ends with RunFailed and is
     * returned with status Failed instead of throwing.
     *
     * @param callable(ChatEvent): (bool|null) $sink
     */
    public function streamTo(callable $sink): ChatResult {
        return $this->runtime->run($this->spec(), $sink, false);
    }

    private function spec(): RunSpec {
        if ($this->used) {
            throw new WinterLogicException('A ChatClientRequest runs once; call prompt() again')
                ->withWinterErrorCode(AiError::INVALID_USE);
        }
        $this->used = true;
        if ($this->messages === []) {
            throw new WinterLogicException('A run needs at least one message')
                ->withWinterErrorCode(AiError::INVALID_USE);
        }
        return new RunSpec(
            $this->messages,
            $this->system,
            $this->tools,
            new ChatOptions($this->model, $this->maxTokens, $this->effort),
            $this->maxIterations,
            $this->maxRunTokens,
            $this->cancel,
        );
    }

    private static function atLeast(int $value, int $min, string $what): int {
        if ($value < $min) {
            throw new WinterInvalidArgumentException($what . ' must be >= ' . $min)
                ->withWinterErrorCode(AiError::INVALID_USE);
        }
        return $value;
    }
}
