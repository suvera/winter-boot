<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area AOP: core/aop and stereotype/aop. Numbers are never reused or renumbered. */
enum AopError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED          = 'WINTER-AOP-0000';
    case AROUND_PROCEED_REUSED = 'WINTER-AOP-0001';
    case AROUND_NOT_ADVISED    = 'WINTER-AOP-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified AOP error',
            self::AROUND_PROCEED_REUSED => 'Around advice proceeded on a completed or running invocation',
            self::AROUND_NOT_ADVISED => 'Around advice requires native interception',
        };
    }
}
