<?php
declare(strict_types=1);

namespace dev\winterframework\resilience\concurrent;

use dev\winterframework\coroutine\CoroutineScopeProviders;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\code\RetryError;

/**
 * A per-worker permit pool (2.4+). Inside a coroutine it is a
 * Swoole\Coroutine\Channel of capacity `limit`, created lazily in the
 * worker (never in the master); outside one (CLI, boot) a plain counter
 * that fails fast. Permits are re-entrant per coroutine: a nested call on
 * the same limiter in the same coroutine takes no second permit.
 */
final class ConcurrencyLimiter {
    private ?Channel $chan = null;
    private int $inUseNoCo = 0;
    /** @var array<string, array{0: int, 1: bool}> scope id => [depth, counter mode] */
    private array $holders = [];
    /** @var array<string, true> scopes with the safety-net defer registered */
    private array $deferred = [];

    public function __construct(public readonly string $name, public readonly int $limit) {
        if ($limit < 1) {
            throw new WinterInvalidArgumentException('limit must be >= 1')
                ->withWinterErrorCode(RetryError::INVALID_CONCURRENCY_LIMIT);
        }
    }

    /** A held permit, or null when none was free within $waitMs (0 = try once, -1 = wait). */
    public function acquire(int $waitMs): ?PermitHandle {
        $inCo = self::inCoroutine();
        $scope = CoroutineScopeProviders::shared()->getScopeId()
            ?? ($inCo ? 'swoole-cid-' . Coroutine::getCid() : 'process');
        if (isset($this->holders[$scope])) {
            $this->holders[$scope][0]++;
            return new PermitHandle(fn() => $this->leave($scope));
        }

        if (!$inCo) {
            if ($this->inUseNoCo >= $this->limit) {
                return null;
            }
            $this->inUseNoCo++;
            $this->holders[$scope] = [1, true];
            return new PermitHandle(fn() => $this->leave($scope));
        }

        $chan = $this->chan ??= new Channel($this->limit);
        if ($waitMs === 0) {
            // Never push($x, 0): on a full channel a zero timeout blocks forever.
            $ok = !$chan->isFull() && $chan->push(true, 0.001);
        } else {
            $ok = $chan->push(true, $waitMs < 0 ? -1 : $waitMs / 1000);
        }
        if (!$ok) {
            return null;
        }
        $this->holders[$scope] = [1, false];
        if (!isset($this->deferred[$scope])) {
            // Once per coroutine, so a long-lived coroutine calling the method
            // in a loop does not pile up defers.
            $this->deferred[$scope] = true;
            CoroutineScopeProviders::shared()->defer(function () use ($scope): void {
                unset($this->deferred[$scope]);
                // Safety net: a coroutine that ended without releasing.
                if (isset($this->holders[$scope])) {
                    $this->holders[$scope][0] = 1;
                    $this->leave($scope);
                }
            });
        }
        return new PermitHandle(fn() => $this->leave($scope));
    }

    public function inUse(): int {
        return ($this->chan !== null ? $this->chan->length() : 0) + $this->inUseNoCo;
    }

    /** Number of scopes holding a permit (tests). */
    public function holderCount(): int {
        return count($this->holders);
    }

    private function leave(string $scope): void {
        if (!isset($this->holders[$scope])) {
            return;
        }
        if (--$this->holders[$scope][0] > 0) {
            return;
        }
        $counter = $this->holders[$scope][1];
        unset($this->holders[$scope]);
        if ($counter) {
            $this->inUseNoCo = max(0, $this->inUseNoCo - 1);
        } else {
            $this->chan?->pop(0.001);
        }
    }

    private static function inCoroutine(): bool {
        return extension_loaded('swoole') && class_exists(Coroutine::class) && Coroutine::getCid() > 0;
    }
}
