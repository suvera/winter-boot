<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Resilience;

use dev\winterframework\resilience\retry\RetryContext;
use dev\winterframework\resilience\retry\RetryListener;
use dev\winterframework\stereotype\Component;
use Throwable;

/** Records every listener callback (names, attempts and classes only). */
class RecordingRetryListener implements RetryListener {
    /** @var string[] */
    public array $events = [];

    public function onRetry(RetryContext $ctx, Throwable $failure, int $nextDelayMs): void {
        $this->events[] = 'retry:' . $ctx->getName() . ':' . $ctx->getAttempt() . ':' . $failure::class . ':' . $nextDelayMs;
    }

    public function onExhausted(RetryContext $ctx, Throwable $last): void {
        $this->events[] = 'exhausted:' . $ctx->getAttempt() . ':' . $last::class;
    }

    public function onSuccess(RetryContext $ctx, mixed $result): void {
        $this->events[] = 'success:' . $ctx->getAttempt();
    }
}

#[Component]
class DiscoveredRetryListener extends RecordingRetryListener {
}

#[Component]
class ThrowingRetryListener implements RetryListener {
    public function onRetry(RetryContext $ctx, Throwable $failure, int $nextDelayMs): void {
        throw new \RuntimeException('listener bug');
    }

    public function onExhausted(RetryContext $ctx, Throwable $last): void {
        throw new \RuntimeException('listener bug');
    }

    public function onSuccess(RetryContext $ctx, mixed $result): void {
        throw new \RuntimeException('listener bug');
    }
}

/** Not a bean: never discovered. */
class UndeclaredRetryListener extends RecordingRetryListener {
}
