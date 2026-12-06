<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling;

/**
 * Every scheduled task definition by id: built in the master at boot,
 * read-only afterwards and inherited by every forked process (the HTTP
 * workers' actuator and the scheduler processes).
 */
final class ScheduledTaskRegistry {
    /** @var array<int, ScheduledTaskDefinition> */
    private array $definitions = [];

    public function nextId(): int {
        return count($this->definitions) + 1;
    }

    public function add(ScheduledTaskDefinition $def): void {
        $this->definitions[$def->id] = $def;
    }

    public function get(int $id): ?ScheduledTaskDefinition {
        return $this->definitions[$id] ?? null;
    }

    /** @return array<int, ScheduledTaskDefinition> */
    public function all(): array {
        return $this->definitions;
    }
}
