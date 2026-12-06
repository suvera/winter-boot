<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\retry;

use dev\winterframework\coroutine\CoroutineScopeProviders;

/**
 * Which methods a #[Retryable] is really retrying right now, per coroutine
 * (2.4+). The retry re-enters the method for each attempt, with a new AOP
 * execution context, so an inner #[CircuitBreaker] learns it from here:
 * it then leaves failures to the retry instead of running its fallback.
 *
 * Static by necessity (the aspects are shared), keyed by coroutine scope id
 * so concurrent coroutines never see each other's entries; entered and left
 * in a finally, with a defer() safety net per scope.
 */
final class RetryingCalls {
    /** @var array<string, array<string, int>> scope id => "class::method" => depth */
    private static array $active = [];

    private function __construct() {
    }

    public static function enter(string $method): void {
        $scope = self::scope();
        if (!isset(self::$active[$scope])) {
            self::$active[$scope] = [];
            CoroutineScopeProviders::shared()->defer(static function () use ($scope): void {
                unset(self::$active[$scope]);
            });
        }
        self::$active[$scope][$method] = (self::$active[$scope][$method] ?? 0) + 1;
    }

    public static function leave(string $method): void {
        $scope = self::scope();
        if (!isset(self::$active[$scope][$method])) {
            return;
        }
        if (--self::$active[$scope][$method] <= 0) {
            unset(self::$active[$scope][$method]);
        }
        if (self::$active[$scope] === []) {
            unset(self::$active[$scope]);
        }
    }

    public static function isRetrying(string $method): bool {
        return isset(self::$active[self::scope()][$method]);
    }

    /** Scopes holding an entry (tests: 0 after calls). */
    public static function pendingScopes(): int {
        return count(self::$active);
    }

    private static function scope(): string {
        return CoroutineScopeProviders::shared()->getScopeId() ?? 'main';
    }
}
