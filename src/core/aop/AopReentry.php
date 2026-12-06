<?php
declare(strict_types=1);

namespace dev\winterframework\core\aop;

use dev\winterframework\coroutine\CoroutineScopeProviders;

/**
 * Re-entry tokens for around aspects (2.4+). AopInvocation::proceed()
 * arms a token for (class, method) right before it calls the method again;
 * the very next NativeAopDriver::begin() for that method in the same
 * coroutine consumes it and pre-skips the aspects ordered up to the
 * around aspect, so only the inner aspects and the body run.
 *
 * Intentionally static: begin() is called by the extension by name. The
 * map is keyed by coroutine scope id, so two coroutines retrying the same
 * method never see each other's token (retry yields between attempts).
 * A token is consumed before anything can yield and disarmed in a finally;
 * the first token of a coroutine also registers a defer() safety net.
 */
final class AopReentry {
    /** Execution-context variable marking a re-entered (inner) frame. */
    public const QUIET = 'winter.aop.reentry';

    /** @var array<string, array<string, int>> scope id => "class::method" => first inner index */
    private static array $tokens = [];

    public static function arm(string $class, string $method, int $fromIndex): void {
        $scope = self::scope();
        if (!isset(self::$tokens[$scope])) {
            self::$tokens[$scope] = [];
            CoroutineScopeProviders::shared()->defer(static function () use ($scope): void {
                unset(self::$tokens[$scope]);
            });
        }
        self::$tokens[$scope][$class . '::' . $method] = $fromIndex;
    }

    /** The armed first inner index for this call, consumed; null when not re-entered. */
    public static function consume(string $class, string $method): ?int {
        $scope = self::scope();
        $key = $class . '::' . $method;
        if (!isset(self::$tokens[$scope][$key])) {
            return null;
        }
        $from = self::$tokens[$scope][$key];
        self::disarm($class, $method);
        return $from;
    }

    public static function disarm(string $class, string $method): void {
        $scope = self::scope();
        unset(self::$tokens[$scope][$class . '::' . $method]);
        if (isset(self::$tokens[$scope]) && self::$tokens[$scope] === []) {
            unset(self::$tokens[$scope]);
        }
    }

    /** Number of coroutine scopes holding a token (tests: must be 0 after calls). */
    public static function pendingScopes(): int {
        return count(self::$tokens);
    }

    public static function reset(): void {
        self::$tokens = [];
    }

    private static function scope(): string {
        return CoroutineScopeProviders::shared()->getScopeId() ?? 'main';
    }
}
