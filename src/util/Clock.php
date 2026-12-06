<?php
declare(strict_types=1);

namespace dev\winterframework\util;

/** The single core clock (README P7): inject it where time must be testable. */
interface Clock {
    /** Milliseconds since the Unix epoch. */
    public function nowMs(): int;
}
