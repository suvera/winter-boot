<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

/** A parsed, comparable API version (2.4+). Immutable; "2" equals "2.0.0". */
final class ApiVersion implements \Stringable {

    public function __construct(
        public readonly int $major,
        public readonly int $minor = 0,
        public readonly int $patch = 0
    ) {
    }

    public function compareTo(ApiVersion $other): int {
        return [$this->major, $this->minor, $this->patch] <=> [$other->major, $other->minor, $other->patch];
    }

    public function equals(ApiVersion $other): bool {
        return $this->compareTo($other) === 0;
    }

    /** Canonical "1.2.0": the cache, label and header form. */
    public function __toString(): string {
        return $this->major . '.' . $this->minor . '.' . $this->patch;
    }
}
