<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/McpInvokerTest.php';

use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\WinterAopInterceptor;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\coroutine\CoroutineScopeProvider;
use dev\winterframework\coroutine\CoroutineScopeProviders;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\reflection\ClassResource;
use dev\winterframework\reflection\MethodResource;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiter;
use dev\winterframework\resilience\concurrent\ConcurrencyLimiterRegistry;
use dev\winterframework\resilience\concurrent\ConcurrencyLimitExceededException;
use dev\winterframework\resilience\concurrent\PermitHandle;
use dev\winterframework\resilience\stereotype\ConcurrencyLimit;
use dev\winterframework\type\AttributeList;
use dev\winterframework\util\log\LoggerManager;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use winterBootTests\Fixtures\Validation\VSpyAspect;
use winterBootTests\Fixtures\Validation\VSpyStereo;
use winterBootTests\Fixtures\Validation\VTransferService;
use winterBootTests\Fixtures\Validation\VUserController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** A scope provider whose current scope id the test sets. */
final class ClFakeScope implements CoroutineScopeProvider {
    public ?string $id = 'scope-a';

    public function isInCoroutine(): bool {
        return false;
    }

    public function getScopeId(): ?string {
        return $this->id;
    }

    public function defer(callable $fn): void {
    }
}

/** Design 04 §6.4: the bulkhead outside coroutines (counter mode) and its rejection. */
final class ConcurrencyLimitTest extends TestCase {

    private ClFakeScope $scope;

    private function withScope(callable $fn): mixed {
        $this->scope = new ClFakeScope();
        $prop = new \ReflectionProperty(CoroutineScopeProviders::class, 'instance');
        $prev = $prop->getValue();
        $prop->setValue(null, $this->scope);
        ConcurrencyLimiterRegistry::resetFallback();
        try {
            return $fn();
        } finally {
            $prop->setValue(null, $prev);
            ConcurrencyLimiterRegistry::resetFallback();
        }
    }

    private static function stereo(int $limit, string $name = 'cl-test'): ConcurrencyLimit {
        return new ConcurrencyLimit(limit: $limit, name: $name);
    }

    private function interceptor(array $attributes): WinterAopInterceptor {
        $methRes = new MethodResource();
        $methRes->setMethod(RefMethod::getInstance(new \ReflectionMethod(VTransferService::class, 'transfer')));
        $methRes->setAttributes(AttributeList::ofArray($attributes));
        return new WinterAopInterceptor(new ClassResource(), $methRes, new ApplicationContextData(), new McpTestCtx());
    }

    public function testCounterFallbackOutsideCoroutine(): void {
        $this->withScope(function () {
            $l = new ConcurrencyLimiter('c', 2);
            $a = $l->acquire(0);
            $this->scope->id = 'scope-b';
            $b = $l->acquire(0);
            $this->scope->id = 'scope-c';
            $this->assertNull($l->acquire(0), 'full');
            $this->assertNull($l->acquire(500), 'outside coroutines it never waits');
            $this->assertSame(2, $l->inUse());
            $a->release();
            $this->assertTrue($l->acquire(0) instanceof PermitHandle);
            $b->release();
        });
    }

    public function testReentrantSameScope(): void {
        $this->withScope(function () {
            $l = new ConcurrencyLimiter('r', 1);
            $outer = $l->acquire(0);
            $inner = $l->acquire(0);
            $this->assertTrue($inner instanceof PermitHandle, 'a nested call takes no second permit');
            $inner->release();
            $this->assertSame(1, $l->inUse());
            $outer->release();
            $this->assertSame(0, $l->inUse());
            $this->assertSame(0, $l->holderCount());
        });
    }

    public function testSharedNameConflictingLimitFailsBoot(): void {
        $reg = new ConcurrencyLimiterRegistry();
        $reg->configure(\dev\winterframework\reflection\ClassResources::ofValues(), new McpTestProps());
        $this->assertSame(4, $reg->limitFor(self::stereo(4, 'legacy'), 'A::a'));
        $this->assertSame(4, $reg->limitFor(self::stereo(4, 'legacy'), 'A::b'));
        try {
            $reg->limitFor(self::stereo(5, 'legacy'), 'A::c');
            $this->assertTrue(false, 'must fail');
        } catch (AnnotationException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'shared limiters need one limit'), $e->getMessage());
        }
        $over = new ConcurrencyLimiterRegistry();
        $over->configure(\dev\winterframework\reflection\ClassResources::ofValues(), new McpTestProps([
            'winter.resilience.concurrencyLimit.limits.legacy' => 9,
            'my.limit' => 3,
        ]));
        $this->assertSame(9, $over->limitFor(self::stereo(4, 'legacy'), 'A::a'), 'limits.<name> wins');
        $this->assertSame(3, $over->limitFor(new ConcurrencyLimit(limitString: '${my.limit}', name: 'p'), 'A::d'));
        try {
            $over->limitFor(new ConcurrencyLimit(limitString: '${missing.limit}', name: 'q'), 'A::e');
            $this->assertTrue(false, 'unresolved property must fail');
        } catch (AnnotationException) {
        }
    }

    public function testPermitReleasedOnStopExecutionOfLaterAspect(): void {
        $this->withScope(function () {
            VSpyAspect::$log = [];
            $stereo = self::stereo(1, 'cache-hit');
            $i = $this->interceptor([$stereo, new VSpyStereo(new VSpyAspect('cache', true))]);
            $ex = new AopExecutionContext(new \stdClass(), []);
            $i->aspectBegin($ex);
            $this->assertTrue($ex->isStopExecution());
            $limiter = ConcurrencyLimiterRegistry::of(null)->all()['cache-hit'];
            $this->assertSame(0, $limiter->inUse(), 'beginFailed(AopStopExecution) released it');

            // Failure path and commit path release too.
            $j = $this->interceptor([$stereo]);
            $ex2 = new AopExecutionContext(new \stdClass(), []);
            $j->aspectBegin($ex2);
            $this->assertSame(1, $limiter->inUse());
            $j->aspectFailed($ex2, new \RuntimeException('x'));
            $this->assertSame(0, $limiter->inUse());
            $ex3 = new AopExecutionContext(new \stdClass(), []);
            $j->aspectBegin($ex3);
            $j->aspectCommit($ex3, 'r');
            $this->assertSame(0, $limiter->inUse());
        });
    }

    public function testReleaseIdempotent(): void {
        $this->withScope(function () {
            $l = new ConcurrencyLimiter('i', 2);
            $p = $l->acquire(0);
            $this->scope->id = 'scope-b';
            $q = $l->acquire(0);
            $p->release();
            $p->release();
            $this->assertSame(1, $l->inUse(), 'a second release frees nothing more');
            $q->release();
        });
    }

    public function testRejectionMessageIsGeneric(): void {
        $e = new ConcurrencyLimitExceededException('legacy-soap', 4);
        $this->assertSame('Service temporarily overloaded', $e->getMessage());
        $this->assertSame(503, $e->getStatus()->getValue());
        $this->assertSame(['Retry-After' => '1'], $e->getResponseHeaders());
        $this->assertSame('legacy-soap', $e->getLimiterName());
        $this->assertSame(4, $e->getLimit());

        $this->withScope(function () {
            $stereo = self::stereo(1, 'svc-limit');
            $held = ConcurrencyLimiterRegistry::of(null)->forStereo($stereo, 'x')->acquire(0);
            $this->scope->id = 'scope-b';
            $i = $this->interceptor([$stereo]);
            try {
                $i->aspectBegin(new AopExecutionContext(new \stdClass(), []));
                $this->assertTrue(false, 'must reject');
            } catch (ConcurrencyLimitExceededException $e) {
                $this->assertSame('svc-limit', $e->getLimiterName());
            }
            $held->release();
        });
    }

    public function testPermitReleasedWhenControllerFails(): void {
        $this->withScope(function () {
            $stereo = self::stereo(1, 'ctl-fail');
            $h = new DispatcherHarness([VUserController::class], [], [
                VUserController::class . '::boom' => [$stereo],
                VUserController::class . '::signup' => [$stereo],
            ]);
            [$status] = $h->call('GET', '/v/boom');
            $this->assertSame(409, $status, 'the body threw');
            $limiter = ConcurrencyLimiterRegistry::of(null)->all()['ctl-fail'];
            $this->assertSame(0, $limiter->inUse(), 'released after a failing body');

            [$status] = $h->call('POST', '/v/signup', [], ['username' => 'taken']);
            $this->assertSame(400, $status, 'a custom constraint failed after AOP begin');
            $this->assertSame(0, $limiter->inUse(), 'released after a failed custom constraint');
            $this->assertSame(0, $limiter->holderCount());

            [$status] = $h->call('POST', '/v/signup', [], ['username' => 'free']);
            $this->assertSame(200, $status, 'the permit is free again');
        });
    }

    public function testRejectionLoggedInfoWithoutStack(): void {
        $this->assertTrue(DispatcherServlet::isExpectedRejection(new ConcurrencyLimitExceededException('n', 1)));
        $this->assertSame(503, DispatcherServlet::traceStatus(
            \dev\winterframework\web\problem\ErrorResponseException::httpStatus(500),
            new ConcurrencyLimitExceededException('n', 1)), 'TRACE FINISH logs the real 503');
        $this->withScope(function () {
            $stereo = self::stereo(1, 'ctl-limit');
            $h = new DispatcherHarness([VUserController::class], [], [VUserController::class . '::list' => [$stereo]]);
            $held = ConcurrencyLimiterRegistry::of(null)->forStereo($stereo, 'x')->acquire(0);
            $this->scope->id = 'scope-b';
            $handler = new TestHandler(Level::Debug);
            LoggerManager::getLogger()->pushHandler($handler);
            try {
                [$status, $body, $res, $raw] = $h->call('GET', '/v/users');
            } finally {
                LoggerManager::getLogger()->popHandler();
                $held->release();
            }
            $this->assertSame(503, $status);
            $this->assertSame(['1'], $res->getHeaders()->get('Retry-After') ?? $res->getHeaders()->get('retry-after'));
            $this->assertTrue(str_contains($raw, 'Service temporarily overloaded'), $raw);
            $this->assertFalse(str_contains($raw, 'ctl-limit'), 'the limiter name never reaches the client');
            $errors = array_filter($handler->getRecords(), fn($r) => $r->level->value >= Level::Error->value);
            $this->assertSame([], array_values($errors), 'no stack trace');
            $info = array_values(array_filter($handler->getRecords(), fn($r) => str_contains($r->message, 'answered 503')));
            $this->assertSame(1, count($info));
            $this->assertSame('INFO', $info[0]->level->getName());
            $limitLine = array_values(array_filter($handler->getRecords(),
                fn($r) => str_contains($r->message, "Concurrency limit 'ctl-limit' reached (1), rejected ")));
            $this->assertSame(1, count($limitLine), 'the limiter name, limit and method are logged server side');
            $this->assertSame('INFO', $limitLine[0]->level->getName());
        });
    }
}
