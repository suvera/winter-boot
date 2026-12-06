<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

/**
 * State of one validation call: violations, visited objects, counters.
 * Created per call and dropped on return; never shared or stored.
 */
final class ValidationRun {

    /** @var ConstraintViolation[] */
    private array $violations = [];
    private bool $truncated = false;
    /** @var array<int, true> spl_object_id => visited */
    private array $visited = [];
    private int $elements = 0;
    private bool $sizeExceeded = false;

    /** @param string[] $groups */
    public function __construct(
        public readonly mixed $root,
        public readonly array $groups,
        public readonly string $phase,
        private int $maxErrors,
        public readonly int $maxDepth,
        public readonly int $maxElements
    ) {
    }

    public function add(ConstraintViolation $v): void {
        if (count($this->violations) >= $this->maxErrors) {
            $this->truncated = true;
            return;
        }
        $this->violations[] = $v;
    }

    /** True once maxErrors is reached and a further violation was dropped, or the list is full. */
    public function isFull(): bool {
        return $this->truncated;
    }

    /** @return ConstraintViolation[] */
    public function getViolations(): array {
        return $this->violations;
    }

    public function isTruncated(): bool {
        return $this->truncated;
    }

    public function hasViolations(): bool {
        return $this->violations !== [];
    }

    /** First visit of this object in the run (cycles are skipped silently). */
    public function visit(object $o): bool {
        $id = spl_object_id($o);
        if (isset($this->visited[$id])) {
            return false;
        }
        $this->visited[$id] = true;
        return true;
    }

    /** Counts one list element; false once maxElements is exceeded. */
    public function countElement(): bool {
        if ($this->sizeExceeded) {
            return false;
        }
        if (++$this->elements > $this->maxElements) {
            $this->sizeExceeded = true;
            return false;
        }
        return true;
    }

    public function isSizeExceeded(): bool {
        return $this->sizeExceeded;
    }

    public function exception(): ConstraintViolationException {
        return new ConstraintViolationException($this->violations, $this->truncated);
    }
}
