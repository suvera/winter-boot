<?php
declare(strict_types=1);

namespace dev\winterframework\event;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\event\outbox\OutboxStore;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\exception\WinterException;

/**
 * The ApplicationEventPublisher bean (2.4+). Listener beans are looked up
 * through the context at call time, so proxies apply and nothing is built
 * at boot.
 */
class DefaultApplicationEventPublisher implements ApplicationEventPublisher {

    /** @param \Closure(): OutboxStore|null $outbox built on first durable publish */
    public function __construct(
        private readonly ApplicationContext $ctx,
        private readonly EventListenerRegistry $registry,
        private readonly EventsConfig $config,
        private readonly ?\Closure $outbox = null,
    ) {
    }

    private ?OutboxStore $store = null;

    public function publish(object $event): string {
        $eventId = OutboxStore::uuid();
        $listeners = $this->registry->forEvent($event);
        $durable = array_values(array_filter($listeners, fn(EventListenerDefinition $d) => $d->durable));
        if ($durable !== []) {
            EventCodec::assertDecodable(get_class($event));
            $payload = EventCodec::encode($event);
            if (strlen($payload) > $this->config->maxPayloadBytes) {
                throw new WinterException('Event ' . get_class($event) . ' encodes to ' . strlen($payload)
                    . ' bytes, over winter.events.outbox.maxPayloadBytes')->withWinterErrorCode(EventError::PAYLOAD_TOO_LARGE);
            }
            $this->store()->insert($eventId, get_class($event), $payload,
                array_map(fn(EventListenerDefinition $d) => ['listenerId' => $d->id], $durable));
        }
        foreach ($listeners as $def) {
            if (!$def->durable) {
                $this->ctx->beanByClass($def->className)->{$def->methodName}($event);
            }
        }
        return $eventId;
    }

    private function store(): OutboxStore {
        if ($this->store === null) {
            if ($this->outbox === null) {
                throw new WinterException('Durable listeners need winter.events.outbox.enabled')
                    ->withWinterErrorCode(EventError::OUTBOX_DISABLED);
            }
            $this->store = ($this->outbox)();
        }
        return $this->store;
    }
}
