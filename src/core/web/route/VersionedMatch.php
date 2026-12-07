<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\route;

use dev\winterframework\core\web\MatchedRequestMapping;

/** The outcome of a versioned route lookup (2.4+). */
final class VersionedMatch {
    public const MATCH = 0;
    public const NO_PATH = 1;
    public const MISSING_VERSION = 2;
    public const NOT_ACCEPTABLE = 3;

    public function __construct(public readonly int $outcome, public readonly ?MatchedRequestMapping $match = null) {
    }
}
