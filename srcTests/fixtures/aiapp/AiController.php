<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\ai\chat\ChatClient;
use dev\winterframework\ai\chat\event\ChatEvent;
use dev\winterframework\ai\exception\AiAuthenticationException;
use dev\winterframework\ai\exception\AiRateLimitedException;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\RequestParam;

#[RestController]
class AiController {
    #[Autowired]
    private ApplicationContext $ctx;

    #[GetMapping(path: '/ai/chat')]
    public function chat(#[RequestParam] string $q, #[RequestParam] string $tools): array {
        $events = [];
        $result = $this->client()->prompt($q)
            ->tools(...array_filter(explode(',', $tools)))
            ->streamTo(function (ChatEvent $e) use (&$events): void {
                $events[] = $e->type() . ($e->type() === 'tool.finished' ? ':' . $e->toArray()['outcome'] : '');
            });
        return [
            'status' => $result->status->value,
            'text' => $result->text(),
            'events' => $events,
            'seen' => AiToolGuard::$seen,
            'refunds' => AiTools::$refunds,
        ];
    }

    #[GetMapping(path: '/ai/call')]
    public function call(#[RequestParam] string $q, #[RequestParam] string $tools): array {
        return ['text' => $this->client()->prompt($q)->tools(...array_filter(explode(',', $tools)))->call()->text()];
    }

    #[GetMapping(path: '/ai/beans')]
    public function beans(): array {
        return ['client' => $this->ctx->hasBeanByClass(ChatClient::class)];
    }

    #[GetMapping(path: '/ai/ratelimited')]
    public function rateLimited(): array {
        throw new AiRateLimitedException();
    }

    #[GetMapping(path: '/ai/auth')]
    public function auth(): array {
        throw new AiAuthenticationException();
    }

    private function client(): ChatClient {
        return $this->ctx->beanByClass(ChatClient::class);
    }
}
