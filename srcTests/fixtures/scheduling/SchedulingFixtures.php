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

/** In-memory LockStore expiring leases on a FakeClock; records every call. */
class ClockLockStore implements \dev\winterframework\util\concurrent\LockStore {
    /** @var array<string, array{0: string, 1: int}> name => [owner, expiresAtMs] */
    public array $leases = [];
    public array $calls = [];
    public bool $down = false;

    public function __construct(public \dev\winterframework\util\Clock $clock) {
    }

    public function acquire(string $name, string $owner, int $ttlMs): bool {
        $this->calls[] = ['acquire', $name, $ttlMs];
        if ($this->down) {
            throw new \RuntimeException('store down');
        }
        $now = $this->clock->nowMs();
        if (isset($this->leases[$name]) && $this->leases[$name][1] > $now && $this->leases[$name][0] !== $owner) {
            return false;
        }
        $this->leases[$name] = [$owner, $ttlMs > 0 ? $now + $ttlMs : PHP_INT_MAX];
        return true;
    }

    public function release(string $name, string $owner): bool {
        $this->calls[] = ['release', $name];
        if (($this->leases[$name][0] ?? null) === $owner) {
            unset($this->leases[$name]);
            return true;
        }
        return false;
    }

    public function refresh(string $name, string $owner, int $ttlMs): bool {
        $this->calls[] = ['refresh', $name, $ttlMs];
        $now = $this->clock->nowMs();
        if (($this->leases[$name][0] ?? null) !== $owner || $this->leases[$name][1] <= $now) {
            return false;
        }
        $this->leases[$name][1] = $now + $ttlMs;
        return true;
    }

    public function heldUntilMs(string $name): ?int {
        $l = $this->leases[$name] ?? null;
        return ($l !== null && $l[1] > $this->clock->nowMs()) ? $l[1] : null;
    }
}

/** Jobs for definition and attribute tests. */
class CronJobs {
    public function nightly(): void {
    }

    public function withReturn(): int {
        return 1;
    }
}

/** PropertyContext over flat "a.b.c" keys. */
class MapProps implements \dev\winterframework\core\context\PropertyContext {
    public function __construct(private array $data = []) {
    }

    public function get(string $name, mixed $default = null): mixed {
        if (!array_key_exists($name, $this->data) && $default === null) {
            throw new \dev\winterframework\exception\PropertyException('no property ' . $name);
        }
        return $this->data[$name] ?? $default;
    }

    public function set(string $name, mixed $value): mixed {
        $old = $this->data[$name] ?? null;
        $this->data[$name] = $value;
        return $old;
    }

    public function getStr(string $name, ?string $default = null): string {
        return (string)$this->get($name, $default);
    }

    public function getBool(string $name, ?bool $default = null): bool {
        return (bool)$this->get($name, $default);
    }

    public function getInt(string $name, ?int $default = null): int {
        return (int)$this->get($name, $default);
    }

    public function getFloat(string $name, ?float $default = null): float {
        return (float)$this->get($name, $default);
    }

    public function getAll(): array {
        return $this->data;
    }

    public function has(string $name): bool {
        return array_key_exists($name, $this->data);
    }
}

/** Bean context for scheduling tests; records name lookups and instantiations. */
class SchedTestCtx extends \dev\winterframework\core\context\WinterApplicationContextBuilder {
    public function __construct(public array $byClass = [], public array $byName = []) {
    }

    public function beanByClass(string $class): ?object {
        $this->instantiated++;
        return $this->byClass[$class] ?? throw new \RuntimeException('no bean ' . $class);
    }

    public function beanByName(string $name): ?object {
        $this->instantiated++;
        return $this->byName[$name] ?? throw new \RuntimeException('no bean ' . $name);
    }

    public array $asked = [];
    public int $instantiated = 0;

    public function hasBeanByName(string $name): bool {
        $this->asked[] = $name;
        return isset($this->byName[$name]);
    }

    public function hasBeanByClass(string $class): bool {
        return isset($this->byClass[$class]);
    }

    public function getId(): string {
        return 'test';
    }

    public function getApplicationName(): string {
        return 'test';
    }

    public function getApplicationVersion(): string {
        return 'test';
    }

    public function getStartupDate(): int {
        return 0;
    }
}
