<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\support;

use dev\winterframework\util\concurrent\LockWait;

/**
 * Sleeps without blocking a Swoole worker: inside a coroutine only the
 * waiting coroutine yields (works with hook_flags 0), outside one it is a
 * plain usleep. One implementation, LockWait::sleepMs().
 */
final class CoSleep {
    public static function sleepMs(int $ms): void {
        LockWait::sleepMs($ms);
    }
}
