<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use dev\winterframework\resilience\concurrent\ConcurrencyLimiter;
use dev\winterframework\resilience\concurrent\PermitHandle;
use Swoole\Coroutine;
use function Swoole\Coroutine\run;

/** Design 04 §7.4: the per-worker bulkhead on a Swoole\Coroutine\Channel. */
class ConcurrencyLimitSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testAtMostLimitInside(): void {
        Coroutine::set(['hook_flags' => 0]);
        $l = new ConcurrencyLimiter('swoole-max', 3);
        $inside = 0;
        $max = 0;
        $done = 0;
        run(function () use ($l, &$inside, &$max, &$done): void {
            for ($i = 0; $i < 10; $i++) {
                Coroutine::create(function () use ($l, &$inside, &$max, &$done): void {
                    $p = $l->acquire(2000);
                    if ($p === null) {
                        return;
                    }
                    $inside++;
                    $max = max($max, $inside);
                    Coroutine::sleep(0.01);
                    $inside--;
                    $p->release();
                    $done++;
                });
            }
        });
        $this->check($done === 10, 'all 10 ran, got ' . $done);
        $this->check($max === 3, 'max inside ' . $max);
        $this->check($l->inUse() === 0 && $l->holderCount() === 0, 'everything released');
    }

    public function testFailFastRejects(): void {
        Coroutine::set(['hook_flags' => 0]);
        $l = new ConcurrencyLimiter('swoole-ff', 3);
        $result = 'unset';
        $ms = -1;
        run(function () use ($l, &$result, &$ms): void {
            for ($i = 0; $i < 3; $i++) {
                Coroutine::create(function () use ($l): void {
                    $p = $l->acquire(0);
                    Coroutine::sleep(0.2);
                    $p?->release();
                });
            }
            Coroutine::create(function () use ($l, &$result, &$ms): void {
                $start = hrtime(true);
                $result = $l->acquire(0);
                $ms = intdiv(hrtime(true) - $start, 1_000_000);
            });
        });
        $this->check($result === null, 'rejected when full');
        $this->check($ms >= 0 && $ms < 50, 'fail-fast took ' . $ms . ' ms');
    }

    public function testWaitMsAcquiresWhenReleased(): void {
        Coroutine::set(['hook_flags' => 0]);
        $l = new ConcurrencyLimiter('swoole-wait', 1);
        $got = null;
        $ms = -1;
        run(function () use ($l, &$got, &$ms): void {
            Coroutine::create(function () use ($l): void {
                $p = $l->acquire(0);
                Coroutine::sleep(0.05);
                $p?->release();
            });
            Coroutine::create(function () use ($l, &$got, &$ms): void {
                $start = hrtime(true);
                $got = $l->acquire(500);
                $ms = intdiv(hrtime(true) - $start, 1_000_000);
                $got?->release();
            });
        });
        $this->check($got instanceof PermitHandle, 'acquired after the release');
        $this->check($ms >= 30 && $ms < 400, 'waited ' . $ms . ' ms');
    }

    public function testReentrantSameCoroutine(): void {
        Coroutine::set(['hook_flags' => 0]);
        $l = new ConcurrencyLimiter('swoole-re', 1);
        $ok = false;
        $other = 'unset';
        run(function () use ($l, &$ok, &$other): void {
            Coroutine::create(function () use ($l, &$ok, &$other): void {
                $outer = $l->acquire(0);
                $inner = $l->acquire(0);
                $ok = $outer !== null && $inner !== null;
                $inner?->release();
                Coroutine::create(function () use ($l, &$other): void {
                    $other = $l->acquire(0);   // another coroutine: still limited
                });
                $outer?->release();
            });
        });
        $this->check($ok, 'nested acquire in the same coroutine must not deadlock');
        $this->check($other === null, 'another coroutine is still limited while the outer permit is held');
        $this->check($l->inUse() === 0, 'released');
    }

    public function testPermitFreedWhenCoroutineEndsWithoutRelease(): void {
        Coroutine::set(['hook_flags' => 0]);
        $l = new ConcurrencyLimiter('swoole-leak', 1);
        $after = null;
        run(function () use ($l, &$after): void {
            Coroutine::create(function () use ($l): void {
                $l->acquire(0);   // never released: the defer() safety net frees it
            });
            Coroutine::create(function () use ($l, &$after): void {
                Coroutine::sleep(0.01);
                $after = $l->acquire(0);
                $after?->release();
            });
        });
        $this->check($after instanceof PermitHandle, 'the abandoned permit was recovered at coroutine end');
    }
}
