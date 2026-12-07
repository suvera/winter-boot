<?php
declare(strict_types=1);

namespace winterBootTests\Fixtures\Events;

interface Shape {
}

final class Point implements Shape {
    public function __construct(public readonly int $x = 0) {
    }
}

final class UntypedArrayEvent {
    public function __construct(public readonly array $items) {
    }
}

final class SerializableEvent implements \JsonSerializable {
    public function __construct(private readonly int $id) {
    }

    public function jsonSerialize(): array {
        return ['id' => $this->id];
    }
}

final class InterfacePropertyEvent {
    public function __construct(public readonly Shape $shape) {
    }
}

abstract class BaseEvent {
    public function __construct(public readonly string $tenant, public readonly int $version = 1) {
    }
}

final class ChildEvent extends BaseEvent {
    /** @param Point[] $points */
    public function __construct(string $tenant, public readonly array $points) {
        parent::__construct($tenant, 2);
    }
}

final class ShapeListener {
    public function onShape(Shape $s): void {
    }
}
