<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\concurrent;

use Closure;

/** One held permit; release() is idempotent. */
final class PermitHandle {
    private bool $released = false;

    public function __construct(private Closure $onRelease) {
    }

    public function release(): void {
        if ($this->released) {
            return;
        }
        $this->released = true;
        ($this->onRelease)();
    }

    public function isReleased(): bool {
        return $this->released;
    }
}
