<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

/** State of one retried call, local to its coroutine. */
final class RetryContext {
    private int $attempt = 0;
    private int $startNs;

    public function __construct(private string $name) {
        $this->startNs = hrtime(true);
    }

    public function getName(): string {
        return $this->name;
    }

    /** 1-based, the current attempt. */
    public function getAttempt(): int {
        return $this->attempt;
    }

    public function getElapsedMs(): int {
        return intdiv(hrtime(true) - $this->startNs, 1_000_000);
    }

    /** @internal */
    public function nextAttempt(): int {
        return ++$this->attempt;
    }
}
