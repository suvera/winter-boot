<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/** SLIDING_WINDOW: approximate sliding window counter; TOKEN_BUCKET: refill at limit/window, capacity burst (redis store only). */
enum RateLimitAlgorithm: string {
    case SLIDING_WINDOW = 'SLIDING_WINDOW';
    case TOKEN_BUCKET = 'TOKEN_BUCKET';
}
