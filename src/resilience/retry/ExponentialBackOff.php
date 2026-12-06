<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\RetryError;

/**
 * delay(n) = min(maxMs, initialMs * multiplier^(n-2)), then +/- jitter
 * as a fraction of it (random_int, no shared mt_rand state), never < 0.
 */
final class ExponentialBackOff implements BackOff {
    public function __construct(
        public readonly int $initialMs,
        public readonly float $multiplier = 2.0,
        public readonly int $maxMs = 5000,
        public readonly float $jitter = 0.1
    ) {
        if ($initialMs < 0 || $multiplier < 1.0 || $maxMs < $initialMs || $jitter < 0.0 || $jitter > 1.0) {
            throw new WinterInvalidArgumentException('Invalid backoff: initialMs >= 0, multiplier >= 1.0, '
                . 'maxMs >= initialMs, 0.0 <= jitter <= 1.0')
                ->withWinterErrorCode(RetryError::INVALID_RETRY_ATTRIBUTE);
        }
    }

    public function delayMs(int $attempt): int {
        $n = max(0, $attempt - 2);
        $d = (float)$this->initialMs * ($this->multiplier ** $n);
        $d = min((float)$this->maxMs, $d);
        if ($this->jitter > 0.0 && $d > 0.0) {
            $span = (int)round($d * $this->jitter);
            if ($span > 0) {
                $d += random_int(-$span, $span);
            }
        }
        return max(0, (int)round($d));
    }
}
