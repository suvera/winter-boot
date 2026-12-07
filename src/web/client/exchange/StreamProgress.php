<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

/** Per-call state of one invoke() (a local, never shared): stream items delivered, last terminal failure. */
final class StreamProgress {
    public bool $delivered = false;
    public ?\Throwable $terminalError = null;
}
