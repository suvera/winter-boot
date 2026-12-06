<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\resilience\retry\RetryContext;
use dev\winterframework\resilience\retry\RetryListener;
use dev\winterframework\stereotype\Component;
use Throwable;

/** Discovered RetryListener bean: counts retries per name. */
#[Component]
class ResilienceRetryListener implements RetryListener {
    /** @var array<string, int> */
    public static array $retries = [];

    public function onRetry(RetryContext $ctx, Throwable $failure, int $nextDelayMs): void {
        self::$retries[$ctx->getName()] = (self::$retries[$ctx->getName()] ?? 0) + 1;
    }

    public function onExhausted(RetryContext $ctx, Throwable $last): void {
    }

    public function onSuccess(RetryContext $ctx, mixed $result): void {
    }
}
