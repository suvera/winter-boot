<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use RuntimeException;
use Throwable;

/**
 * Thrown by RetryTemplate::execute(wrapFailures: true) when the work never
 * succeeded. getPrevious() is the last failure. The message names only the
 * retry and the attempt count, never a failure message.
 */
final class RetryException extends RuntimeException {
    /** @param Throwable[] $failures */
    public function __construct(string $name, private int $attempts, private array $failures) {
        $last = $failures === [] ? null : $failures[array_key_last($failures)];
        parent::__construct('Retry \'' . $name . '\' failed after ' . $attempts . ' attempt(s)', 0, $last);
    }

    /** @return list<Throwable> at most the last 10 attempt failures */
    public function getFailures(): array {
        return array_values($this->failures);
    }

    public function getAttempts(): int {
        return $this->attempts;
    }
}
