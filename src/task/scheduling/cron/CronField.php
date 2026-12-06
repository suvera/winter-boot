<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling\cron;

/** One parsed cron field: the allowed values as a sorted list and a lookup set. */
final class CronField {
    /** @var array<int, true> */
    private array $set = [];

    /**
     * @param int[] $values sorted, unique
     * @param bool $star the field was written as "*" or "?" (unrestricted)
     * @param bool $last day of month "L" (last day of the month)
     */
    public function __construct(
        public readonly string $text,
        public readonly array $values,
        public readonly bool $star = false,
        public readonly bool $last = false
    ) {
        foreach ($values as $v) {
            $this->set[$v] = true;
        }
    }

    public function has(int $v): bool {
        return isset($this->set[$v]);
    }

    /** Smallest allowed value >= $from, or -1. */
    public function nextFrom(int $from): int {
        foreach ($this->values as $v) {
            if ($v >= $from) {
                return $v;
            }
        }
        return -1;
    }

    public function first(): int {
        return $this->values[0] ?? -1;
    }

    /** Smallest gap between consecutive allowed values (wrapping at $span), 0 when single-valued. */
    public function smallestStep(int $span): int {
        $n = count($this->values);
        if ($n < 2) {
            return 0;
        }
        $min = $span - $this->values[$n - 1] + $this->values[0];
        for ($i = 1; $i < $n; $i++) {
            $min = min($min, $this->values[$i] - $this->values[$i - 1]);
        }
        return $min;
    }
}
