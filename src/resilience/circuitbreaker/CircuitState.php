<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\circuitbreaker;

/** The value is the low two bits of a store's state word: (version << 2) | state. */
enum CircuitState: int {
    case CLOSED = 0;
    case OPEN = 1;
    case HALF_OPEN = 2;

    /** For the circuitbreaker_state gauge and the actuator: CLOSED 0, OPEN 1, HALF_OPEN 2. */
    public function gauge(): int {
        return $this->value;
    }
}
