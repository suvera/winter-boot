<?php
declare(strict_types=1);

namespace dev\winterframework\web\version;

/** The version an endpoint declares (2.4+): fixed ("1.2") or baseline ("1.2+", that version and later). */
final class ApiVersionRequirement {

    public function __construct(public readonly ApiVersion $version, public readonly bool $baseline) {
    }

    public function matches(ApiVersion $requested): bool {
        return $this->baseline ? $requested->compareTo($this->version) >= 0 : $requested->equals($this->version);
    }

    /** "=1.2.0" or ">=1.2.0": one endpoint per key, path and method. */
    public function key(): string {
        return ($this->baseline ? '>=' : '=') . $this->version;
    }

    public function __toString(): string {
        return $this->version . ($this->baseline ? '+' : '');
    }
}
