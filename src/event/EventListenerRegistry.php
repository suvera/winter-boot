<?php
declare(strict_types=1);

namespace dev\winterframework\event;

use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\stereotype\event\EventListener;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Every #[EventListener] method, checked at boot (2.4+). Lookups by event
 * class are cached; the cache is bounded by the event classes in the code.
 */
final class EventListenerRegistry {

    public const MAX_ID_BYTES = 255;

    /** @var EventListenerDefinition[] */
    private array $listeners = [];
    /** @var array<string, EventListenerDefinition> durable listeners by id */
    private array $durable = [];
    /** @var array<string, EventListenerDefinition[]> */
    private array $byClass = [];
    /** @var \Closure(self): void|null adds the scanned listeners on first use */
    private ?\Closure $loader = null;

    /**
     * Listeners are collected on first use, so classes modules add in
     * loadModules() (after the context is built) are included. The Swoole
     * master loads them before forking.
     */
    public function setLoader(\Closure $loader): void {
        $this->loader = $loader;
    }

    private function load(): void {
        if ($this->loader !== null) {
            $loader = $this->loader;
            $this->loader = null;
            $loader($this);
        }
    }

    /** @throws AnnotationException WINTER-EVENT-0002 */
    public function add(ReflectionMethod $method, EventListener $attr): EventListenerDefinition {
        $name = $method->getDeclaringClass()->getName() . '::' . $method->getName();
        if ($method->isStatic() || !$method->isPublic()) {
            throw self::invalid($name . ' must be a public, non-static method');
        }
        $params = $method->getParameters();
        if (count($params) < 1 || count($params) > 2) {
            throw self::invalid($name . ' must take the event and, for a durable listener, optionally an EventPublication');
        }
        $type = $params[0]->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()
            || !(class_exists($type->getName()) || interface_exists($type->getName()))) {
            throw self::invalid($name . ': the first parameter must be typed with one event class or interface');
        }
        $wantsPublication = false;
        if (count($params) === 2) {
            $second = $params[1]->getType();
            if (!$attr->durable || !$second instanceof ReflectionNamedType || $second->getName() !== EventPublication::class) {
                throw self::invalid($name . ': the second parameter may only be an EventPublication, on a durable listener');
            }
            $wantsPublication = true;
        }
        $id = $attr->id !== '' ? $attr->id : $name;
        if (strlen($id) > self::MAX_ID_BYTES) {
            throw self::invalid($name . ': listener id longer than ' . self::MAX_ID_BYTES . ' bytes');
        }
        $def = new EventListenerDefinition($id, $method->getDeclaringClass()->getName(), $method->getName(),
            $type->getName(), $attr->order, $attr->durable, $wantsPublication);
        if ($attr->durable) {
            if (isset($this->durable[$id])) {
                throw self::invalid('Two durable listeners share the id "' . $id . '"');
            }
            $this->durable[$id] = $def;
        }
        $this->listeners[] = $def;
        $this->byClass = [];
        return $def;
    }

    /** @return EventListenerDefinition[] matching listeners, durable first, then by order and name */
    public function forEvent(object $event): array {
        $this->load();
        $class = get_class($event);
        if (!isset($this->byClass[$class])) {
            $matches = array_values(array_filter($this->listeners, fn(EventListenerDefinition $d) => $event instanceof $d->eventType));
            usort($matches, fn(EventListenerDefinition $a, EventListenerDefinition $b) =>
                [$b->durable, $a->order, $a->name()] <=> [$a->durable, $b->order, $b->name()]);
            $this->byClass[$class] = $matches;
        }
        return $this->byClass[$class];
    }

    public function durable(string $id): ?EventListenerDefinition {
        $this->load();
        return $this->durable[$id] ?? null;
    }

    /** @return string[] */
    public function durableIds(): array {
        $this->load();
        return array_keys($this->durable);
    }

    public function hasDurable(): bool {
        $this->load();
        return $this->durable !== [];
    }

    /** @return EventListenerDefinition[] */
    public function all(): array {
        $this->load();
        return $this->listeners;
    }

    private static function invalid(string $message): AnnotationException {
        return new AnnotationException('#[EventListener] ' . $message)->withWinterErrorCode(EventError::LISTENER_INVALID);
    }
}
