<?php
declare(strict_types=1);

namespace dev\winterframework\event\outbox;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\System;
use dev\winterframework\event\EventCodec;
use dev\winterframework\event\EventListenerRegistry;
use dev\winterframework\event\EventPublication;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\util\log\Wlf4p;
use Throwable;

/**
 * Delivers outbox rows to durable listeners (2.4+): claim due rows, decode,
 * call, then complete or reschedule. Pure logic; OutboxRelayProcess runs
 * pollOnce() in a loop, each delivery in its own coroutine.
 *
 * Logs name the listener id, row id and exception class only, never the
 * payload or an exception message.
 */
class OutboxRelay {
    use Wlf4p;

    private int $lastCleanup = 0;

    public function __construct(
        private readonly ApplicationContext $ctx,
        private readonly EventListenerRegistry $registry,
        private readonly OutboxStore $store,
        private readonly EventsConfig $config,
    ) {
    }

    /** @return array<int, array<string, mixed>> rows claimed with this token */
    public function claim(string $token, ?int $limit = null): array {
        $limit = min($this->config->batchSize, $limit ?? $this->config->batchSize);
        return $limit < 1 ? [] : $this->store->claim($this->registry->durableIds(), $limit, $token);
    }

    /** Delivers one claimed row. Returns true when the listener succeeded. */
    public function deliver(array $row, string $token): bool {
        $id = (string)$row['id'];
        $listenerId = (string)$row['listener_id'];
        $attempts = (int)$row['attempts'];
        $def = $this->registry->durable($listenerId);
        if ($def === null) {
            // claim() only selects known ids; a redeploy may still race it.
            $this->store->fail($id, $token, $attempts - 1, 'unknown listener');
            return false;
        }
        if ($attempts > $this->config->maxAttempts) {
            // A listener that kills the process never reports its failure:
            // stop retrying once the attempts are used up.
            self::logError('Outbox row ' . $id . ' for ' . $listenerId . ' used up its attempts without completing;'
                . ' marked FAILED');
            $this->store->fail($id, $token, $attempts, 'attempts exhausted', true);
            return false;
        }
        $type = (string)$row['event_type'];
        try {
            if (!class_exists($type) || !is_a($type, $def->eventType, true)) {
                throw new WinterException('Outbox row ' . $id . ': stored event class is not a ' . $def->eventType)
                    ->withWinterErrorCode(EventError::DECODE_FAILED);
            }
            $event = EventCodec::decode($type, (string)$row['payload']);
        } catch (Throwable $e) {
            self::logError('Outbox row ' . $id . ' for ' . $listenerId . ' cannot be decoded (' . get_class($e)
                . '); marked FAILED');
            $this->store->fail($id, $token, $attempts, get_class($e), true);
            return false;
        }
        try {
            $bean = $this->ctx->beanByClass($def->className);
            if ($def->wantsPublication) {
                $bean->{$def->methodName}($event, new EventPublication((string)$row['event_id'], $listenerId, $attempts,
                    (int)$row['published_at']));
            } else {
                $bean->{$def->methodName}($event);
            }
        } catch (Throwable $e) {
            $final = $attempts >= $this->config->maxAttempts;
            self::logWarning('Durable listener ' . $listenerId . ' failed on row ' . $id . ' (attempt ' . $attempts . ', '
                . get_class($e) . ')' . ($final ? '; marked FAILED' : '; will retry'));
            $this->store->fail($id, $token, $attempts, get_class($e));
            return false;
        }
        if (!$this->store->complete($id, $token)) {
            self::logWarning('Outbox row ' . $id . ' for ' . $listenerId . ' was delivered after its claim expired;'
                . ' it may be delivered again (raise winter.events.outbox.claimTtlMs)');
        }
        return true;
    }

    /** One synchronous pass, for tests and non-coroutine callers: returns rows delivered. */
    public function pollOnce(?string $token = null): int {
        $token ??= OutboxStore::uuid();
        $done = 0;
        foreach ($this->claim($token) as $row) {
            $done += $this->deliver($row, $token) ? 1 : 0;
        }
        $this->cleanupIfDue();
        return $done;
    }

    public function cleanupIfDue(): void {
        $now = System::currentTimeMillis();
        if ($now - $this->lastCleanup < 300000) {
            return;
        }
        $this->lastCleanup = $now;
        try {
            $this->store->cleanup($now);
        } catch (Throwable $e) {
            self::logWarning('Outbox cleanup failed (' . get_class($e) . ')');
        }
    }
}
