<?php
declare(strict_types=1);

namespace dev\winterframework\ai\chat;

use dev\winterframework\ai\AiProperties;
use dev\winterframework\ai\runtime\AgentRuntime;
use dev\winterframework\core\context\ApplicationContext;

/**
 * Entry point of the AI layer (2.4+): a stateless, shareable bean; each
 * prompt() is a new single-use request.
 *
 * ```php
 * $answer = $this->chat->prompt('Where is order 42?')
 *     ->system('You are the support agent of ACME.')
 *     ->tools('order_*')
 *     ->call()
 *     ->text();
 * ```
 */
final class ChatClient {
    private readonly AgentRuntime $runtime;

    public function __construct(
        private readonly ChatModel $model,
        private readonly AiProperties $props = new AiProperties(),
        ?ApplicationContext $appCtx = null,
    ) {
        $this->runtime = new AgentRuntime($model, $props, $appCtx);
    }

    public function prompt(?string $user = null): ChatClientRequest {
        $request = new ChatClientRequest($this->runtime, $this->props);
        return $user !== null ? $request->user($user) : $request;
    }

    public function getModel(): ChatModel {
        return $this->model;
    }
}
