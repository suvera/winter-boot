<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\resilience\stereotype\Recover;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\Service;

/** Retried in the booted fixture app (design 04, end to end). */
#[Service]
class ResilienceService {
    /** @var array<string, int> attempts per key (fixture runs one worker) */
    public array $attempts = [];

    #[Retryable(maxAttempts: 3, backoffMs: 1)]
    public function flaky(string $key, int $failures): string {
        $n = $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;
        if ($n <= $failures) {
            throw new \RuntimeException('transient ' . $n);
        }
        return 'ok after ' . $n;
    }

    #[Recover]
    protected function flakyFallback(\RuntimeException $e, string $key, int $failures): string {
        return 'recovered ' . $key;
    }
}
