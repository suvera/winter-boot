<?php
declare(strict_types=1);

namespace dev\winterframework\ai\runtime;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\ai\chat\ChatRequest;
use dev\winterframework\ai\chat\ChatResponse;
use dev\winterframework\ai\chat\ChatResult;
use dev\winterframework\ai\chat\event\ChatEvent;
use dev\winterframework\ai\chat\event\RunFailed;
use dev\winterframework\ai\chat\event\RunFinished;
use dev\winterframework\ai\chat\event\RunStarted;
use dev\winterframework\ai\chat\event\TextDelta;
use dev\winterframework\ai\chat\event\ToolCallFinished;
use dev\winterframework\ai\chat\event\ToolCallStarted;
use dev\winterframework\ai\chat\event\UsageUpdated;
use dev\winterframework\ai\chat\FinishReason;
use dev\winterframework\ai\chat\Message;
use dev\winterframework\ai\chat\ProviderPart;
use dev\winterframework\ai\chat\Role;
use dev\winterframework\ai\chat\RunSpec;
use dev\winterframework\ai\chat\RunStatus;
use dev\winterframework\ai\chat\TextPart;
use dev\winterframework\ai\chat\ToolCallPart;
use dev\winterframework\ai\chat\ToolResultPart;
use dev\winterframework\ai\chat\ToolSpec;
use dev\winterframework\ai\chat\Usage;
use dev\winterframework\ai\exception\AiException;
use dev\winterframework\ai\exception\AiRefusalException;
use dev\winterframework\ai\exception\BudgetExceededException;
use dev\winterframework\ai\exception\MaxIterationsExceededException;
use dev\winterframework\ai\exception\RunCancelledException;
use dev\winterframework\ai\tool\ToolCallback;
use dev\winterframework\ai\tool\ToolNameMapper;
use dev\winterframework\ai\tool\ToolResult;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\mcp\McpToolExecutor;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use Throwable;

/**
 * The tool loop (2.4+). Stateless: every run keeps its state on its own
 * stack frame, so one instance serves all coroutines of a worker.
 *
 * Per model turn: stop on cancel or when the run's tokens reached
 * maxRunTokens; call the model (text streamed to the sink); then
 *  - refusal: fail, and never run the tools of that turn;
 *  - max tokens: complete; tool calls of the cut-off turn are answered
 *    "not executed" and never run (their arguments may be truncated);
 *  - tool calls: run them one by one, in order, and continue;
 *  - otherwise: complete.
 * After maxIterations model calls that still ask for tools the run fails.
 *
 * Logs: one INFO line per run (ids, model, status, counts, tokens); never
 * prompts, outputs, tool arguments or results.
 */
final class AgentRuntime {
    use Wlf4p;

    private const NAME_SHOWN = '/^[A-Za-z0-9_-]{1,128}$/D';

    public function __construct(
        private readonly ChatModel $model,
        private readonly AiProperties $props,
        private readonly ?ApplicationContext $appCtx = null,
    ) {
    }

    /** @param ?callable(ChatEvent): (bool|null) $sink */
    public function run(RunSpec $spec, ?callable $sink, bool $throw): ChatResult {
        $runId = bin2hex(random_bytes(16));
        $parent = $spec->cancel;
        $cancel = CancellationToken::when(static fn(): bool => $parent !== null && $parent->isCancelled());
        $emit = static function (ChatEvent $e) use ($sink, $cancel): void {
            if ($sink !== null && $sink($e) === false) {
                $cancel->cancel('sink');
            }
        };
        $modelName = $spec->options->model ?? $this->model->getDefaultModel();
        $usage = new Usage();
        // Thinking blocks are bound to the exact conversation that produced them
        // (system prompt, tool list, every earlier message): history from an
        // earlier run is sent without them, so a changed prefix never 400s.
        $history = self::withoutProviderParts($spec->messages);
        $last = null;
        $iteration = 0;
        $status = RunStatus::Failed;
        $error = null;

        try {
            $emit(new RunStarted($runId, $modelName));
            $request = $this->appCtx?->getCurrentHttpRequest();
            $bound = ToolBinder::bind($spec->tools, $this->executor(), $request);
            $byName = ToolNameMapper::mapAll($bound, $this->model->maxToolNameLength());
            $specs = [];
            foreach ($byName as $name => $tool) {
                $specs[] = new ToolSpec($name, $tool->getDescription(), $tool->getInputSchema());
            }

            while (true) {
                if ($cancel->isCancelled()) {
                    $status = RunStatus::Cancelled;
                    break;
                }
                if ($iteration >= $spec->maxIterations) {
                    throw new MaxIterationsExceededException();
                }
                if ($spec->maxRunTokens > 0 && $usage->total() >= $spec->maxRunTokens) {
                    throw new BudgetExceededException($usage->total(), $spec->maxRunTokens);
                }
                $iteration++;
                $last = $this->model->stream(
                    new ChatRequest($history, $spec->system, $specs, $spec->options),
                    static function (string $text) use ($emit): void {
                        $emit(new TextDelta($text));
                    },
                    $cancel
                );
                $usage = $usage->plus($last->usage);
                $emit(new UsageUpdated($usage, $iteration));

                $calls = $last->toolCalls();
                if ($last->finishReason === FinishReason::Cancelled) {
                    // A cut-off turn keeps its text only: half a thinking block or
                    // an unanswered tool call would make the history unreplayable.
                    $text = array_values(array_filter($last->message->parts, static fn($p) => $p instanceof TextPart));
                    if ($text !== []) {
                        $history[] = new Message(Role::Assistant, $text);
                    }
                    $status = RunStatus::Cancelled;
                    break;
                }
                if ($last->finishReason === FinishReason::Refusal) {
                    // The refused turn is not kept in the history.
                    throw new AiRefusalException($last->refusalCategory);
                }
                $history[] = $last->message;
                if ($last->finishReason !== FinishReason::ToolCalls || $calls === []) {
                    if ($calls !== []) {
                        // A turn cut off at maxTokens: its arguments may be truncated.
                        $history[] = self::notExecuted($calls, 'not executed: the response was cut off');
                    }
                    $status = RunStatus::Completed;
                    break;
                }
                // A tool result is only read by a next model call: when the limits leave
                // none, the tools never run, so no side effect happens for a failed run.
                if ($iteration >= $spec->maxIterations) {
                    $history[] = self::notExecuted($calls, 'not executed: maxIterations reached');
                    throw new MaxIterationsExceededException();
                }
                if ($spec->maxRunTokens > 0 && $usage->total() >= $spec->maxRunTokens) {
                    $history[] = self::notExecuted($calls, 'not executed: maxRunTokens reached');
                    throw new BudgetExceededException($usage->total(), $spec->maxRunTokens);
                }
                $results = [];
                foreach ($calls as $call) {
                    if ($cancel->isCancelled()) {
                        $results[] = new ToolResultPart($call->id, $call->name, 'not executed: the run was cancelled', true);
                        continue;
                    }
                    $results[] = $this->runTool($call, $byName, $request, $emit);
                }
                $history[] = new Message(Role::Tool, $results);
            }
        } catch (AiException $e) {
            $error = $e;
            $status = RunStatus::Failed;
        } catch (Throwable $e) {
            $this->logRun($runId, $modelName, RunStatus::Failed, $iteration, $usage, 'internal');
            if ($sink !== null) {
                $sink(new RunFailed('internal', WebError::INTERNAL->value, 'The AI request failed'));
            }
            throw $e;
        }

        $result = new ChatResult($status, $last, $runId, $usage, $iteration, $history, $error);
        $this->logRun($runId, $modelName, $status, $iteration, $usage, $error?->getAiCode());
        if ($error !== null) {
            if ($sink !== null) {
                $sink(new RunFailed($error->getAiCode(), $error->getWinterErrorCode()->value,
                    $error->getWinterErrorCode()->template()));
            }
            if ($throw) {
                throw $error;
            }
            return $result;
        }
        if ($sink !== null) {
            $sink(new RunFinished($status, $last?->finishReason, $usage));
        }
        if ($throw && $status === RunStatus::Cancelled) {
            throw new RunCancelledException();
        }
        return $result;
    }

    /** @param array<string, ToolCallback> $byName */
    private function runTool(ToolCallPart $call, array $byName, ?HttpRequest $request, callable $emit): ToolResultPart {
        $tool = $byName[$call->name] ?? null;
        $shownName = $tool?->getName()
            ?? (preg_match(self::NAME_SHOWN, $call->name) === 1 ? $call->name : '(invalid name)');
        $started = hrtime(true);
        $emit(new ToolCallStarted($call->id, $shownName));
        if ($tool === null) {
            $result = ToolResult::error('unknown tool: ' . $shownName, ToolResult::UNKNOWN_TOOL);
        } elseif ($call->arguments === null) {
            $result = ToolResult::error('invalid JSON arguments', ToolResult::INVALID_ARGUMENTS);
        } else {
            try {
                $result = $tool->call($call->arguments, $request);
            } catch (Throwable $e) {
                self::logException($e, 'AI tool "' . $tool->getName() . '" failed. ');
                $result = ToolResult::error('internal error', ToolResult::INTERNAL);
            }
        }
        $emit(new ToolCallFinished($call->id, $shownName, $result->outcome, (hrtime(true) - $started) / 1e6));
        return new ToolResultPart($call->id, $call->name, self::cap($result->text, $this->props->maxToolOutputBytes),
            $result->isError());
    }

    /** At most $max bytes, cut at a UTF-8 boundary, with a note of the original size. */
    public static function cap(string $text, int $max): string {
        $len = strlen($text);
        if ($len <= $max) {
            return $text;
        }
        $suffix = "\n[truncated: %d of " . $len . ' bytes]';
        $kept = mb_strcut($text, 0, max(0, $max - strlen(sprintf($suffix, $max))), 'UTF-8');
        return $kept . sprintf($suffix, strlen($kept));
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private static function withoutProviderParts(array $messages): array {
        $out = [];
        foreach ($messages as $m) {
            $parts = array_values(array_filter($m->parts, static fn($p) => !$p instanceof ProviderPart));
            if ($parts !== [] || $m->parts === []) {
                $out[] = count($parts) === count($m->parts) ? $m : new Message($m->role, $parts);
            }
        }
        return $out;
    }

    /** @param list<ToolCallPart> $calls */
    private static function notExecuted(array $calls, string $why): Message {
        return new Message(Role::Tool, array_map(
            static fn(ToolCallPart $c) => new ToolResultPart($c->id, $c->name, $why, true),
            $calls
        ));
    }

    private function executor(): ?McpToolExecutor {
        if ($this->appCtx === null || !$this->appCtx->hasBeanByClass(McpToolExecutor::class)) {
            return null;
        }
        return $this->appCtx->beanByClass(McpToolExecutor::class);
    }

    private function logRun(string $runId, string $model, RunStatus $status, int $iterations, Usage $usage, ?string $code): void {
        self::logInfo('AI run', [
            'runId' => $runId,
            'provider' => $this->model->getProvider(),
            'model' => $model,
            'status' => $status->value,
            'iterations' => $iterations,
            'inputTokens' => $usage->inputTokens,
            'outputTokens' => $usage->outputTokens,
            'code' => $code ?? '-',
        ]);
    }
}
