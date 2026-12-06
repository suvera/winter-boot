<?php
declare(strict_types=1);

namespace dev\winterframework\type;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use OutOfBoundsException;
use dev\winterframework\exception\code\TypeAssertError;
use dev\winterframework\exception\builtin\WinterOutOfBoundsException;

abstract class ArrayList implements Countable, ArrayAccess, IteratorAggregate {

    protected bool $emptyList = false;

    /**
     * @var mixed[]
     */
    protected array $values = [];

    public function count(): int {
        return count($this->values);
    }

    public function clear(): void {
        $this->values = [];
    }

    public function getArray(): array {
        return $this->values;
    }

    public function offsetExists(mixed $offset): bool {
        return array_key_exists($offset, $this->values);
    }

    public function offsetUnset(mixed $offset): void {
        if (isset($this->values[$offset])) {
            unset($this->values[$offset]);
        }
    }

    public function offsetGet(mixed $offset): mixed {
        if (isset($this->values[$offset])) {
            return $this->values[$offset];
        }
        return null;
    }

    public function getIterator(): ArrayIterator {
        return new ArrayIterator($this->values);
    }

    public function addAll(array $items): void {
        foreach ($items as $value) {
            $this[] = $value;
        }
    }

    public function offsetSet(mixed $offset, mixed $value): void {
        if ($this->emptyList) {
            throw new WinterOutOfBoundsException('Could not add item to "EmptyList" object')
                ->withWinterErrorCode(TypeAssertError::EMPTY_LIST_IMMUTABLE);
        }
        if (is_null($offset)) {
            $this->values[] = $value;
        } else {
            $this->values[$offset] = $value;
        }
    }

    public static function ofValues(mixed ...$values): static {
        return static::ofArray($values);
    }

    public static function ofArray(array $values): static {
        $obj = new static();

        foreach ($values as $value) {
            $obj[] = $value;
        }

        return $obj;
    }

    public final static function emptyList(): static {
        // Uncached: one shared static leaked across empty-list subtypes.
        $list = new static();
        $list->emptyList = true;
        return $list;
    }

}