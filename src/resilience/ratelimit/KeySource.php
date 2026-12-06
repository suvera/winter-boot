<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\ratelimit;

/** What a #[RateLimited] limit counts per (2.4+). */
enum KeySource: string {
    case IP = 'ip';
    case HEADER = 'header';
    case PRINCIPAL = 'principal';
    case ARGUMENT = 'argument';
    case CUSTOM = 'custom';
    case GLOBAL = 'global';
}
