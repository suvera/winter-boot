<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Scheduling;

/** Records each call; work() optionally sleeps in the coroutine. */
class SchedTarget {
    public array $calls = [];
    public float $sleep = 0.0;
    public bool $fail = false;

    public function work(): void {
        $this->calls[] = microtime(true);
        if ($this->sleep > 0) {
            \Swoole\Coroutine::sleep($this->sleep);
        }
        if ($this->fail) {
            throw new \RuntimeException('job failed');
        }
    }

    public function other(): void {
        $this->calls[] = microtime(true);
    }
}
