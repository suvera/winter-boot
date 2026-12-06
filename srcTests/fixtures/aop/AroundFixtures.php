<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Aop;

use Attribute;
use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\AopInvocation;
use dev\winterframework\core\aop\ex\AopStopExecution;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AroundAspect;
use dev\winterframework\stereotype\aop\OrderedAopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use Throwable;

/** Shared event log of the fixture aspects. */
final class TLog {
    /** @var string[] */
    public static array $log = [];
    public static int $beginThrows = 0;
}

/** Test around aspect: retries the inner pipeline up to $times. */
final class TRetryAspect implements AroundAspect {
    public function __construct(private int $times, private string $name) {
    }

    public function around(AopContext $ctx, AopExecutionContext $exCtx, AopInvocation $inv): mixed {
        for ($i = 1; ; $i++) {
            try {
                TLog::$log[] = $this->name . ':attempt' . $i;
                return $inv->proceed();
            } catch (Throwable $e) {
                if ($i >= $this->times) {
                    throw $e;
                }
            }
        }
    }

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        TLog::$log[] = $this->name . ':begin';
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        TLog::$log[] = $this->name . ':beginFailed:' . ($ex instanceof AopStopExecution ? 'stop' : $ex::class);
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
        TLog::$log[] = $this->name . ':commit';
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
        TLog::$log[] = $this->name . ':commitFailed';
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        TLog::$log[] = $this->name . ':failed';
    }
}

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class TRetry implements OrderedAopStereoType {
    public function __construct(public int $times = 3, public int $order = -500, public string $name = 'retry') {
    }

    public function getOrder(): int {
        return $this->order;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return new TRetryAspect($this->times, $this->name);
    }

    public function init(object $ref): void {
    }
}

/** Recorder; mode "throwBegin" throws while TLog::$beginThrows > 0, "stop" stops execution. */
final class TRecAspect implements WinterAspect {
    public function __construct(private string $name, private string $mode) {
    }

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        TLog::$log[] = $this->name . ':begin';
        if ($this->mode === 'throwBegin' && TLog::$beginThrows > 0) {
            TLog::$beginThrows--;
            throw new \RuntimeException('lock busy');
        }
        if ($this->mode === 'stop') {
            $exCtx->stopExecution('cached');
        }
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        TLog::$log[] = $this->name . ':beginFailed:' . ($ex instanceof AopStopExecution ? 'stop' : $ex::class);
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
        TLog::$log[] = $this->name . ':commit';
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
        TLog::$log[] = $this->name . ':commitFailed';
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
        TLog::$log[] = $this->name . ':failed';
    }
}

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class TRec implements OrderedAopStereoType {
    public function __construct(public string $name = 'rec', public int $order = 0, public string $mode = '') {
    }

    public function getOrder(): int {
        return $this->order;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return new TRecAspect($this->name, $this->mode);
    }

    public function init(object $ref): void {
    }
}

/** Natively advised in the around tests. */
class TAroundService {
    public int $runs = 0;
    public ?Throwable $lastThrown = null;

    public function callFlaky(): string {
        return $this->flaky();
    }

    #[TRetry(times: 3)]
    #[TRec]
    protected function flaky(): string {
        $this->runs++;
        if ($this->runs < 3) {
            throw new \RuntimeException('transient ' . $this->runs);
        }
        return 'ok after ' . $this->runs;
    }

    #[TRec]
    #[TRetry(times: 3)]
    public function settle(int $id): void {
        $this->runs++;
        if ($this->runs < 2) {
            throw new \RuntimeException('once');
        }
    }

    #[TRetry(times: 3)]
    #[TRec(mode: 'throwBegin')]
    #[TRec(name: 'outer', order: -600)]
    public function lockBusy(): string {
        $this->runs++;
        return 'locked work';
    }

    #[TRetry(times: 3)]
    #[TRec(mode: 'stop')]
    #[TRec(name: 'outer', order: -600)]
    public function cached(): string {
        $this->runs++;
        return 'computed';
    }

    #[TRetry(times: 3)]
    #[TRec]
    public function always(): string {
        $this->runs++;
        $this->lastThrown = new \DomainException('attempt ' . $this->runs);
        throw $this->lastThrown;
    }

    #[TRetry(times: 2, order: -600, name: 'outerRetry')]
    #[TRetry(times: 2, order: -500, name: 'innerRetry')]
    #[TRec]
    public function nested(): string {
        $this->runs++;
        if ($this->runs < 4) {
            throw new \RuntimeException('fail ' . $this->runs);
        }
        return 'nested ok ' . $this->runs;
    }

    #[TRetry(times: 2)]
    public function wrongType(): int {
        $this->runs++;
        return $this->runs;
    }

    #[\dev\winterframework\task\async\stereotype\Async]
    #[TRetry(times: 3)]
    public function asyncJob(): void {
        $this->runs++;
        if ($this->runs < 2) {
            throw new \RuntimeException('async once');
        }
    }

    #[TRetry(times: 3)]
    public function recurse(int $depth): int {
        $this->runs++;
        return $depth <= 0 ? 0 : 1 + $this->recurse($depth - 1);
    }
}

/** Around aspect returning a value of the wrong type. */
final class TWrongTypeAspect implements AroundAspect {
    public function around(AopContext $ctx, AopExecutionContext $exCtx, AopInvocation $inv): mixed {
        $inv->proceed();
        return 'not an int';
    }

    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
    }

    public function beginFailed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
    }

    public function commit(AopContext $ctx, AopExecutionContext $exCtx, mixed $result): void {
    }

    public function commitFailed(AopContext $ctx, AopExecutionContext $exCtx, mixed $result, Throwable $ex): void {
    }

    public function failed(AopContext $ctx, AopExecutionContext $exCtx, Throwable $ex): void {
    }
}

#[Attribute(Attribute::TARGET_METHOD)]
final class TWrongType implements OrderedAopStereoType {
    public function getOrder(): int {
        return -500;
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return new TWrongTypeAspect();
    }

    public function init(object $ref): void {
    }
}

class TWrongTypeService {
    #[TWrongType]
    public function count(): int {
        return 1;
    }
}
