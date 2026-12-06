<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\schedapp;

use dev\winterframework\stereotype\Component;
use dev\winterframework\stereotype\Value;
use dev\winterframework\task\scheduling\stereotype\Scheduled;

/**
 * Writes "start <pid>" and "finally <pid>" lines to the marker file named by
 * winter.schedtest.marker, so a test can see whether a run was cut short by a stop.
 */
#[Component]
class SchedFixtureJobs {
    #[Value('${winter.schedtest.marker}')]
    private string $marker = '';

    #[Value('${winter.schedtest.sleep}')]
    private int $sleepSeconds = 2;

    #[Scheduled(fixedDelayString: '${winter.schedtest.delay}')]
    public function slow(): void {
        $this->mark('start');
        try {
            for ($i = 0; $i < $this->sleepSeconds * 10; $i++) {
                \Swoole\Coroutine::sleep(0.1);
            }
            $this->mark('end');
        } finally {
            $this->mark('finally');
        }
    }

    /** Cluster-once job; its cron comes from winter.schedtest.lockedCron ("-" disables it). */
    #[Scheduled(cron: '${winter.schedtest.lockedCron}', onePodOnly: true, lockManager: 'schedLockManager',
        lockAtMostFor: 30, lockName: 'schedtest:locked')]
    public function locked(): void {
        $this->mark('lstart');
        try {
            for ($i = 0; $i < $this->sleepSeconds * 10; $i++) {
                \Swoole\Coroutine::sleep(0.1);
            }
        } finally {
            $this->mark('lfinally');
        }
    }

    private function mark(string $what): void {
        if ($this->marker !== '') {
            file_put_contents($this->marker, $what . ' ' . getmypid() . ' ' . microtime(true) . "\n", FILE_APPEND);
        }
    }
}
