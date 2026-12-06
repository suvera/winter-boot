<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\WinterAopInterceptor;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\resilience\stereotype\Retryable;
use dev\winterframework\stereotype\aop\AopContext;
use dev\winterframework\stereotype\aop\AopStereoType;
use dev\winterframework\stereotype\aop\WinterAspect;
use dev\winterframework\type\AttributeList;
use dev\winterframework\util\concurrent\LockException;
use winterBootTests\Fixtures\Validation\VOrderedSpyStereo;
use winterBootTests\Fixtures\Validation\VSpyAspect;
use winterBootTests\Fixtures\Validation\VSpyStereo;
use winterBootTests\Fixtures\Validation\VTransferService;
use winterBootTests\Support\TestCase;

/** A spy whose begin() throws a LockException (a busy #[Lockable]). */
final class AoThrowingSpy extends VSpyAspect {
    public function begin(AopContext $ctx, AopExecutionContext $exCtx): void {
        parent::begin($ctx, $exCtx);
        throw new LockException('busy');
    }
}

/** An attribute wrapping a fixed aspect at a fixed order, standing in for a real stereotype. */
final class AoStereo implements AopStereoType {
    public function __construct(private WinterAspect $aspect) {
    }

    public function isPerInstance(): bool {
        return false;
    }

    public function getAspect(): WinterAspect {
        return $this->aspect;
    }

    public function init(object $ref): void {
    }
}

/**
 * Design 04 §6.2/§7.2: aspect order, pre-skipped aspects (the re-entry
 * frame) and the guard tests for inner begin failures.
 */
final class AspectOrderTest extends TestCase {

    private function interceptor(array $attributes): WinterAopInterceptor {
        $methRes = new MethodResource();
        $methRes->setMethod(RefMethod::getInstance(new \ReflectionMethod(VTransferService::class, 'transfer')));
        $methRes->setAttributes(AttributeList::ofArray($attributes));
        return new WinterAopInterceptor(new ClassResource(), $methRes, new ApplicationContextData(), new McpTestCtx());
    }

    public function testUnorderedAspectsKeepDeclarationOrder(): void {
        VSpyAspect::$log = [];
        $i = $this->interceptor([new VSpyStereo(new VSpyAspect('a')), new VSpyStereo(new VSpyAspect('b'))]);
        $i->aspectBegin(new AopExecutionContext(new \stdClass(), []));
        $this->assertSame(['a:begin', 'b:begin'], VSpyAspect::$log);
    }

    public function testRetryableSortsBeforeDeclaredEarlierTransactional(): void {
        $this->assertSame(-500, (new Retryable())->getOrder());
        $this->assertSame(-200, (new ConcurrencyLimit(limit: 1))->getOrder());
        $txn = new VSpyStereo(new VSpyAspect('txn'));
        $limit = new VOrderedSpyStereo(new VSpyAspect('limit'), (new ConcurrencyLimit(limit: 1))->getOrder());
        $retry = new VOrderedSpyStereo(new VSpyAspect('retry'), (new Retryable())->getOrder());
        $sorted = WinterAopInterceptor::orderedAopAttributes([$txn, $limit, $retry]);
        $this->assertSame([$retry, $limit, $txn], $sorted);
    }

    public function testCommitOrderFollowsSortedOrder(): void {
        VSpyAspect::$log = [];
        $i = $this->interceptor([
            new VSpyStereo(new VSpyAspect('txn')),
            new VOrderedSpyStereo(new VSpyAspect('limit'), -200),
        ]);
        $ex = new AopExecutionContext(new \stdClass(), []);
        $i->aspectBegin($ex);
        $i->aspectCommit($ex, 'r');
        $this->assertSame(['limit:begin', 'txn:begin', 'limit:commit', 'txn:commit'], VSpyAspect::$log);
    }

    public function testPreSkippedAspectsDoNotBegin(): void {
        VSpyAspect::$log = [];
        $i = $this->interceptor([new VSpyStereo(new VSpyAspect('outer')), new VSpyStereo(new VSpyAspect('inner'))]);
        $ex = new AopExecutionContext(new \stdClass(), []);
        $ex->addSkippedAspect(0);
        $i->aspectBegin($ex);
        $i->aspectCommit($ex, 'r');
        $this->assertSame(['inner:begin', 'inner:commit'], VSpyAspect::$log);
    }

    // Guard test: pins WinterAopInterceptor::aspectBeginFailed() skipping pre-skipped aspects.
    public function testInnerBeginFailureSkipsPreSkippedAspects(): void {
        VSpyAspect::$log = [];
        $i = $this->interceptor([new VSpyStereo(new VSpyAspect('outer')), new AoStereo(new AoThrowingSpy('lock'))]);
        $ex = new AopExecutionContext(new \stdClass(), []);
        $ex->addSkippedAspect(0);
        try {
            $i->aspectBegin($ex);
            $this->assertTrue(false, 'must throw');
        } catch (LockException) {
        }
        $this->assertSame(['lock:begin', 'lock:beginFailed'], VSpyAspect::$log);
    }

    // Guard test: the same for a stopExecution() (a #[Cacheable] hit).
    public function testInnerStopExecutionSkipsPreSkippedAspects(): void {
        VSpyAspect::$log = [];
        $i = $this->interceptor([new VSpyStereo(new VSpyAspect('outer')), new VSpyStereo(new VSpyAspect('cache', true))]);
        $ex = new AopExecutionContext(new \stdClass(), []);
        $ex->addSkippedAspect(0);
        $i->aspectBegin($ex);
        $this->assertTrue($ex->isStopExecution());
        $this->assertSame(['cache:begin', 'cache:beginFailed'], VSpyAspect::$log);
    }

    public function testInterceptorHasNoMutableCallState(): void {
        $ref = new \ReflectionClass(WinterAopInterceptor::class);
        foreach ($ref->getProperties() as $p) {
            if ($p->isStatic()) {
                continue;
            }
            $this->assertTrue(in_array($p->getName(), ['aopContexts', 'aspects', 'class', 'method', 'ctxData', 'appCtx'], true),
                'unexpected per-interceptor state: ' . $p->getName());
        }
        $this->assertSame([], array_keys($ref->getConstants()), 'the never-read state constants are gone');
    }

    public function testAopContextCarriesIndexAndInterceptor(): void {
        $a = new VSpyStereo(new VSpyAspect('a'));
        $b = new VOrderedSpyStereo(new VSpyAspect('b'), -10);
        $i = $this->interceptor([$a, $b]);
        $ctxs = (new \ReflectionProperty(WinterAopInterceptor::class, 'aopContexts'))->getValue($i);
        $this->assertSame([0, 1], array_map(fn(AopContext $c) => $c->getIndex(), $ctxs));
        $this->assertSame($b, $ctxs[0]->getStereoType(), 'index is post-sort');
        $this->assertSame($i, $ctxs[0]->getInterceptor());
    }
}
