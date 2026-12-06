<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';

use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\exception\WinterException;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Fixtures\Validation\VPathController;
use winterBootTests\Support\TestCase;

/**
 * Path variables are cast to their declared type before the call (STEP 2.5):
 * `bool` "/false" binds false, an int above PHP_INT_MAX answers 400, and
 * int/float/string values are what weak-mode coercion gave before.
 */
final class PathVariableCastTest extends TestCase {

    private static ?DispatcherHarness $harness = null;

    /** @return array{0: int, 1: mixed} status, value the endpoint received (null when not called) */
    private function get(string $uri): array {
        self::$harness ??= new DispatcherHarness([VPathController::class]);
        VPathController::$seen = [];
        [$status] = self::$harness->call('GET', $uri);
        return [$status, VPathController::$seen[0] ?? null];
    }

    public function testBoolFalsePathVariableIsFalse(): void {
        $this->assertSame([200, false], $this->get('/p/flag/false'));
        $this->assertSame([200, true], $this->get('/p/flag/true'));
    }

    public function testIntOverflowPathVariableIs400(): void {
        $this->assertSame([400, null], $this->get('/p/num/9223372036854775808'));
        $this->assertSame([400, null], $this->get('/p/num/99999999999999999999999'));
    }

    public function testLeadingZeroIntPathVariableStillBinds(): void {
        $this->assertSame([200, 7], $this->get('/p/num/007'));
        $this->assertSame([200, 0], $this->get('/p/num/0'));
        $this->assertSame([200, 0], $this->get('/p/num/000'));
    }

    public function testIntMaxBoundaryBinds(): void {
        $this->assertSame([200, PHP_INT_MAX], $this->get('/p/num/9223372036854775807'));
        $this->assertSame([200, PHP_INT_MAX], $this->get('/p/num/0009223372036854775807'));
    }

    public function testIntAndFloatUnchanged(): void {
        $this->assertSame([200, 42], $this->get('/p/num/42'));
        $this->assertSame([200, 3.25], $this->get('/p/price/3.25'));
        $this->assertSame([200, 'abc'], $this->get('/p/name/abc'));
    }

    public function testCastPathVariableHelper(): void {
        $this->assertSame(7, DispatcherServlet::castPathVariable('007', 'int', 'n'));
        $this->assertSame(PHP_INT_MAX, DispatcherServlet::castPathVariable((string)PHP_INT_MAX, 'int', 'n'));
        $this->assertThrows(WinterException::class, fn() => DispatcherServlet::castPathVariable('9223372036854775808', 'int', 'n'));
        $this->assertSame(1.5, DispatcherServlet::castPathVariable('1.5', 'float', 'n'));
        $this->assertFalse(DispatcherServlet::castPathVariable('false', 'bool', 'n'));
        $this->assertTrue(DispatcherServlet::castPathVariable('true', 'bool', 'n'));
        $this->assertSame('x', DispatcherServlet::castPathVariable('x', 'string', 'n'));
        // "$" in the route regex admits one trailing newline: typed values ignore it.
        $this->assertTrue(DispatcherServlet::castPathVariable("true\n", 'bool', 'n'));
        $this->assertSame(PHP_INT_MAX, DispatcherServlet::castPathVariable(PHP_INT_MAX . "\n", 'int', 'n'));
        $this->assertSame(12, DispatcherServlet::castPathVariable("12\n", 'int', 'n'));
        $this->assertSame("x\n", DispatcherServlet::castPathVariable("x\n", 'string', 'n'));
    }
}
