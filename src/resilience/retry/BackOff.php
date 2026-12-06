<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

interface BackOff {
    /** Delay in ms before attempt $attempt (2..n). */
    public function delayMs(int $attempt): int;
}
