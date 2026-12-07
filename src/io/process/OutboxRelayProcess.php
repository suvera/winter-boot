<?php
declare(strict_types=1);

namespace dev\winterframework\io\process;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\event\outbox\OutboxRelay;
use dev\winterframework\event\outbox\OutboxStore;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Outbox relay (2.4+): polls the outbox and delivers due rows to durable
 * listeners, each in its own coroutine (so a listener's own transaction
 * gets its own scoped connection), at most maxConcurrency at once. Several
 * relays, on this pod or others, share the table safely through claims.
 *
 * On SIGTERM it stops claiming, waits for in-flight deliveries up to the
 * grace, and exits; rows still claimed are retried after claimTtlMs.
 */
class OutboxRelayProcess extends ServerWorkerProcess {

    public function __construct(
        WinterServer $wServer,
        ApplicationContext $ctx,
        private readonly OutboxRelay $relay,
        private readonly EventsConfig $config,
        private readonly int $workerId,
        private readonly int $graceSeconds,
    ) {
        parent::__construct($wServer, $ctx);
    }

    public function getProcessType(): int {
        return ProcessType::OUTBOX_RELAY;
    }

    public function getProcessId(): string {
        return 'relay-' . $this->workerId;
    }

    protected function run(): void {
        self::logInfo('Outbox relay ' . $this->getProcessId() . ' started, pid ' . getmypid());
        $this->installGracefulStop();
        $slots = new Channel($this->config->maxConcurrency);
        $inFlight = 0;
        $failures = 0;
        while (!$this->isStopRequested()) {
            $free = $this->config->maxConcurrency - $inFlight;
            if ($free < 1) {
                // Claim only what can start now: a claimed row waiting for a
                // slot could outlive its claim and be delivered twice.
                Coroutine::sleep(0.02);
                continue;
            }
            $token = OutboxStore::uuid();
            $rows = [];
            try {
                $rows = $this->relay->claim($token, $free);
                $failures = 0;
            } catch (Throwable $e) {
                $failures++;
                if ($failures === 1 || $failures % 60 === 0) {
                    self::logWarning('Outbox relay could not poll (' . get_class($e) . '), failures in a row: ' . $failures);
                }
                $this->sleepUnlessStopped(min(30.0, $this->config->pollIntervalMs / 1000 * $failures));
                continue;
            }
            foreach ($rows as $row) {
                $slots->push(true);
                $inFlight++;
                Coroutine::create(function () use ($row, $token, $slots, &$inFlight): void {
                    try {
                        $this->relay->deliver($row, $token);
                    } catch (Throwable $e) {
                        self::logWarning('Outbox delivery error (' . get_class($e) . ')');
                    } finally {
                        $inFlight--;
                        $slots->pop();
                    }
                });
            }
            $this->relay->cleanupIfDue();
            if (count($rows) < $free) {
                $this->sleepUnlessStopped($this->config->pollIntervalMs / 1000);
            }
        }
        $deadline = microtime(true) + $this->graceSeconds;
        while ($inFlight > 0 && microtime(true) < $deadline) {
            Coroutine::sleep(0.05);
        }
        $this->finishGracefulStop();
        self::logInfo('Outbox relay ' . $this->getProcessId() . ' stopped' . ($inFlight > 0
            ? ' with ' . $inFlight . ' deliveries unfinished (retried after the claim expires)' : ''));
    }

    private function sleepUnlessStopped(float $seconds): void {
        $until = microtime(true) + $seconds;
        while (!$this->isStopRequested() && microtime(true) < $until) {
            Coroutine::sleep(min(0.1, max(0.01, $until - microtime(true))));
        }
    }
}
