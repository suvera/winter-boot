<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

require_once dirname(__DIR__) . '/McpInvokerTest.php';

use dev\winterframework\core\aop\AopReentry;
use dev\winterframework\resilience\retry\RetryExecutor;
use dev\winterframework\resilience\retry\RetryPolicy;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\resilience\retry\RetryTemplate;
use dev\winterframework\resilience\stereotype\Retryable;
use Swoole\Coroutine;
use winterBootTests\McpTestCtx;
use winterBootTests\Support\NativeAdvice;
use function Swoole\Coroutine\run;

/** Natively advised: every caller id fails twice, yielding inside each attempt. */
class RetrySwooleService {
    /** @var array<int, int> */
    public array $attempts = [];

    #[Retryable(maxAttempts: 3, backoffMs: 5, multiplier: 1.0, jitter: 0.5)]
    public function work(int $id): string {
        $n = $this->attempts[$id] = ($this->attempts[$id] ?? 0) + 1;
        Coroutine::sleep(random_int(1, 5) / 1000);
        if ($n < 3) {
            throw new \RuntimeException('transient');
        }
        return 'ok-' . $id . '-' . $n;
    }
}

/** Design 04 §8: retry backoff under Swoole coroutines (hook_flags 0). */
class RetrySwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testBackoffYieldsWorker(): void {
        RetryExecutor::resetStatics();
        Coroutine::set(['hook_flags' => 0]);
        $ticks = 0;
        $ticksDuringBackoff = -1;
        $out = null;
        $elapsed = 0;
        run(function () use (&$ticks, &$ticksDuringBackoff, &$out, &$elapsed): void {
            Coroutine::create(function () use (&$ticks): void {
                for ($i = 0; $i < 25; $i++) {
                    $ticks++;
                    Coroutine::sleep(0.01);
                }
            });
            $start = hrtime(true);
            $n = 0;
            $out = RetryTemplate::create(RetryPolicy::builder()->maxAttempts(2)->fixedBackoff(300)->build())
                ->execute(function () use (&$n, &$ticks, &$ticksDuringBackoff) {
                    if (++$n === 1) {
                        $ticksDuringBackoff = $ticks;
                        throw new \RuntimeException('once');
                    }
                    $ticksDuringBackoff = $ticks - $ticksDuringBackoff;
                    return 'done';
                });
            $elapsed = intdiv(hrtime(true) - $start, 1_000_000);
        });
        $this->check($out === 'done', 'retried result');
        $this->check($elapsed >= 290, 'backoff slept ' . $elapsed . ' ms');
        $this->check($ticksDuringBackoff >= 20, 'the ticker advanced only ' . $ticksDuringBackoff . ' times during the backoff');
    }

    public function testConcurrentRetriesIndependentTokens(): void {
        RetryExecutor::resetStatics();
        RetryPolicyRegistry::resetFallback();
        Coroutine::set(['hook_flags' => 0]);
        $svc = new RetrySwooleService();
        $results = [];
        NativeAdvice::activate([RetrySwooleService::class], new McpTestCtx(), [Retryable::class]);
        try {
            run(function () use ($svc, &$results): void {
                for ($i = 1; $i <= 20; $i++) {
                    Coroutine::create(function () use ($svc, $i, &$results): void {
                        try {
                            $results[$i] = $svc->work($i);
                        } catch (\Throwable $t) {
                            $results[$i] = $t::class . ': ' . $t->getMessage();
                        }
                    });
                }
            });
            $pending = AopReentry::pendingScopes();
        } finally {
            NativeAdvice::deactivate();
        }
        ksort($results);
        for ($i = 1; $i <= 20; $i++) {
            $this->check(($results[$i] ?? null) === 'ok-' . $i . '-3', 'caller ' . $i . ' got ' . json_encode($results[$i] ?? null));
            $this->check($svc->attempts[$i] === 3, 'caller ' . $i . ' ran ' . $svc->attempts[$i] . ' attempts');
        }
        $this->check($pending === 0, 'no re-entry token left behind: ' . $pending);
    }

    public function testWorksWithHookFlagsZero(): void {
        RetryExecutor::resetStatics();
        Coroutine::set(['hook_flags' => 0]);
        $out = null;
        run(function () use (&$out): void {
            $n = 0;
            $out = RetryTemplate::create(RetryPolicy::builder()->maxAttempts(3)->fixedBackoff(20)->build())
                ->execute(function () use (&$n) {
                    if (++$n < 3) {
                        throw new \RuntimeException('x');
                    }
                    return $n;
                });
        });
        $this->check($out === 3, 'three attempts with Coroutine::sleep backoff and no hooks');
    }
}
