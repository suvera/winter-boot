<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';

use dev\winterframework\core\aop\WinterAopInterceptor;
use dev\winterframework\stereotype\validation\Validated;
use winterBootTests\Fixtures\Validation\VOrderedSpyStereo;
use winterBootTests\Fixtures\Validation\VPathController;
use winterBootTests\Fixtures\Validation\VSpyAspect;
use winterBootTests\Fixtures\Validation\VSpyStereo;
use winterBootTests\Fixtures\Validation\VUserController;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/**
 * Prerequisite P1 (2.4+): aspects begin by OrderedAopStereoType::getOrder()
 * (plain aspects = 0), equal orders in declaration order; P2: no shared
 * per-call state on the interceptor.
 */
final class AopOrderingTest extends TestCase {

    private static function names(array $attrs): array {
        return array_map(function (object $a): string {
            $p = new \ReflectionProperty(VSpyStereo::class, 'aspect');
            $aspect = $p->getValue($a);
            return (new \ReflectionProperty(VSpyAspect::class, 'name'))->getValue($aspect);
        }, $attrs);
    }

    public function testStableSortByOrder(): void {
        $a = new VSpyStereo(new VSpyAspect('a'));
        $b = new VOrderedSpyStereo(new VSpyAspect('b'), -100);
        $c = new VSpyStereo(new VSpyAspect('c'));
        $d = new VOrderedSpyStereo(new VSpyAspect('d'), -1000);
        $e = new VOrderedSpyStereo(new VSpyAspect('e'), 0);
        $f = new VOrderedSpyStereo(new VSpyAspect('f'), 5);
        $sorted = WinterAopInterceptor::orderedAopAttributes([$a, new \stdClass(), $f, $b, $c, $d, $e]);
        $this->assertSame(['d', 'b', 'a', 'c', 'e', 'f'], self::names($sorted));
    }

    public function testPlainAspectsKeepDeclarationOrder(): void {
        $attrs = [new VSpyStereo(new VSpyAspect('x')), new VSpyStereo(new VSpyAspect('y')), new VSpyStereo(new VSpyAspect('z'))];
        $this->assertSame(['x', 'y', 'z'], self::names(WinterAopInterceptor::orderedAopAttributes($attrs)));
    }

    public function testValidatedOrderSitsBetweenSecurityAndResources(): void {
        $v = new Validated();
        $this->assertSame(-100, $v->getOrder());
        $this->assertTrue($v->getOrder() > -1000 && $v->getOrder() < 0);
    }

    // The dispatcher drives controller aspects through the same interceptor, so the sort covers it.
    public function testControllerPathUsesSortedOrder(): void {
        VSpyAspect::$log = [];
        $h = new DispatcherHarness([VUserController::class, VPathController::class], [], [
            VUserController::class . '::list' => [
                new VSpyStereo(new VSpyAspect('tx')),
                new VOrderedSpyStereo(new VSpyAspect('guard'), -1000),
            ],
        ]);
        [$status] = $h->call('GET', '/v/users');
        $this->assertSame(200, $status);
        $this->assertSame(['guard:begin', 'tx:begin', 'guard:commit', 'tx:commit'], VSpyAspect::$log);
    }

    public function testNoSharedCurStateField(): void {
        $this->assertFalse((new \ReflectionClass(WinterAopInterceptor::class))->hasProperty('curState'));
    }
}
