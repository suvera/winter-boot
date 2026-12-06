<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\RetryError;

final class FixedBackOff implements BackOff {
    public function __construct(public readonly int $ms) {
        if ($ms < 0) {
            throw new WinterInvalidArgumentException('Backoff must be >= 0 ms')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
    }

    public function delayMs(int $attempt): int {
        return $this->ms;
    }
}
