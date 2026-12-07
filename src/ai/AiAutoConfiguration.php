<?php
declare(strict_types=1);

namespace dev\winterframework\ai;

use dev\winterframework\ai\chat\ChatClient;
use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\ai\provider\anthropic\AnthropicChatModel;
use dev\winterframework\ai\provider\HttpChatModel;
use dev\winterframework\ai\provider\openai\OpenAiChatModel;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\core\context\WinterBeanProviderContext;
use dev\winterframework\resilience\retry\RetryTemplate;

/**
 * Registers the AI beans when winter.ai exists (2.4+): AiProperties, a
 * ChatModel for the configured provider and a ChatClient. Both are built
 * on first use (no socket before the fork) and registered without
 * overwrite, so an application ChatModel or ChatClient bean wins; the
 * framework ChatClient then uses the application's ChatModel.
 * Without winter.ai nothing is registered.
 */
final class AiAutoConfiguration {

    public function __construct(
        private readonly AiProperties $props,
        private readonly ApplicationContext $ctx,
    ) {
    }

    public static function register(PropertyContext $p, WinterBeanProviderContext $beans, ApplicationContext $ctx): void {
        if (!AiProperties::isPresent($p)) {
            return;
        }
        $props = AiProperties::fromProperties($p);
        if (!$props->enabled) {
            return;
        }
        $beans->registerInternalBean($props, AiProperties::class, false);
        $config = new self($props, $ctx);
        $beans->registerInternalBeanMethod('', ChatModel::class, $config, 'chatModel', [], false);
        $beans->registerInternalBeanMethod('', ChatClient::class, $config, 'chatClient', [], false);
    }

    public function chatModel(): ChatModel {
        $rest = HttpChatModel::restTemplate($this->props);
        $retry = $this->ctx->hasBeanByClass(RetryTemplate::class) ? $this->ctx->beanByClass(RetryTemplate::class) : null;
        return $this->props->provider === 'anthropic'
            ? new AnthropicChatModel($this->props, $rest, $retry)
            : new OpenAiChatModel($this->props, $rest, $retry);
    }

    public function chatClient(): ChatClient {
        return new ChatClient($this->ctx->beanByClass(ChatModel::class), $this->props, $this->ctx);
    }
}
