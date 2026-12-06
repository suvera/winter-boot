<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use Throwable;

/**
 * Observes retries. Bean classes (#[Component]/#[Service]/#[Configuration])
 * implementing it are discovered at boot and called for every #[Retryable]
 * and the injected RetryTemplate. A throwing listener is logged at WARN and
 * never changes the outcome. Listeners are singletons: keep them stateless.
 */
interface RetryListener {
    public function onRetry(RetryContext $ctx, Throwable $failure, int $nextDelayMs): void;

    public function onExhausted(RetryContext $ctx, Throwable $last): void;

    public function onSuccess(RetryContext $ctx, mixed $result): void;
}
