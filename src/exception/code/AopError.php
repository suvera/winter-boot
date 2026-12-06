<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area AOP: core/aop and stereotype/aop. Numbers are never reused or renumbered. */
enum AopError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                = 'WINTER-AOP-0000';
    case AROUND_PROCEED_REUSED       = 'WINTER-AOP-0001';
    case AROUND_NOT_ADVISED          = 'WINTER-AOP-0002';
    case ADVICE_FAILED               = 'WINTER-AOP-0003';
    case RESULT_OWNED                = 'WINTER-AOP-0004';
    case SKIP_FOR_ME                 = 'WINTER-AOP-0005';
    case SKIP_FOR_OTHERS             = 'WINTER-AOP-0006';
    case STOP_EXECUTION              = 'WINTER-AOP-0007';
    case INTERCEPTOR_CLASS_NOT_FOUND = 'WINTER-AOP-0008';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified AOP error',
            self::AROUND_PROCEED_REUSED => 'Around advice proceeded on a completed or running invocation',
            self::AROUND_NOT_ADVISED => 'Around advice requires native interception',
            self::ADVICE_FAILED => 'Aspect advice failed',
            self::RESULT_OWNED => 'An aspect took over the method result',
            self::SKIP_FOR_ME => 'An aspect skipped its own execution',
            self::SKIP_FOR_OTHERS => 'An aspect skipped the remaining aspects',
            self::STOP_EXECUTION => 'An aspect stopped the method execution',
            self::INTERCEPTOR_CLASS_NOT_FOUND => 'Could not find the interceptor class',
        };
    }
}
