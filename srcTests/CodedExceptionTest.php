<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/error-codes/ErrorCodeFixtures.php';

use dev\winterframework\core\aop\ex\AopException;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\builtin\WinterBadMethodCallException;
use dev\winterframework\exception\builtin\WinterInvalidArgumentException;
use dev\winterframework\exception\builtin\WinterLengthException;
use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\builtin\WinterOutOfBoundsException;
use dev\winterframework\exception\builtin\WinterOverflowException;
use dev\winterframework\exception\builtin\WinterRuntimeException;
use dev\winterframework\exception\builtin\WinterTypeError;
use dev\winterframework\exception\builtin\WinterUnexpectedValueException;
use dev\winterframework\exception\builtin\WinterValueError;
use dev\winterframework\exception\builtin\WinterJsonException;
use dev\winterframework\exception\builtin\WinterReflectionException;
use dev\winterframework\exception\code\BindError;
use dev\winterframework\exception\code\McpError;
use dev\winterframework\exception\code\TypeAssertError;
use dev\winterframework\mcp\exception\McpDefinitionException;
use dev\winterframework\pdbc\ex\CannotGetConnectionException;
use dev\winterframework\type\TypeAssert;
use dev\winterframework\type\TypeCast;
use dev\winterframework\util\JsonUtil;
use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\CoreError;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\RetryError;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\resilience\retry\RetryException;
use dev\winterframework\web\http\HttpStatus;
use winterBootTests\Fixtures\ErrorCodes\OutOfStock;
use winterBootTests\Support\TestCase;

/** Doc 15 slice A: the CodedException contract. */
final class CodedExceptionTest extends TestCase {

    public function testClassDefaultCode(): void {
        $this->assertSame(AppError::UNCODED, (new WinterException('x'))->getWinterErrorCode());
        $this->assertSame(AttrError::INVALID_ATTRIBUTE, (new AnnotationException('x'))->getWinterErrorCode());
        $this->assertSame(RetryError::RETRY_EXHAUSTED, (new RetryException('n', 2, []))->getWinterErrorCode());
        $this->assertFalse((new WinterException('x'))->hasExplicitWinterErrorCode());
        $this->assertTrue(new AopException('x') instanceof CodedException);
    }

    public function testExplicitCodeOverridesDefault(): void {
        $e = new AnnotationException('bad')->withWinterErrorCode(RetryError::UNKNOWN_POLICY);
        $this->assertSame(RetryError::UNKNOWN_POLICY, $e->getWinterErrorCode());
        $this->assertTrue($e->hasExplicitWinterErrorCode());
        $this->assertSame('WINTER-RETRY-0005', ErrorCodes::codeOf($e));
    }

    public function testWithCodeKeepsMessageAndIntCode(): void {
        HttpStatus::init();
        $e = new HttpRestException(HttpStatus::$CONFLICT, 'Order exists')
            ->withWinterErrorCode(WebError::PARAM_INVALID, ['name' => 'id']);
        $this->assertSame('Order exists', $e->getMessage());
        $this->assertSame(409, $e->getCode(), 'getCode() stays the status');
        $this->assertSame(['name' => 'id'], $e->getWinterMessageArgs());
        $prev = new \RuntimeException('cause');
        $w = new WinterException('outer', 7, $prev)->withWinterErrorCode(CoreError::INVALID_ERROR_CODES);
        $this->assertSame(7, $w->getCode());
        $this->assertSame($prev, $w->getPrevious());
    }

    public function testArgsSanitizedAndCapped(): void {
        $args = ['name' => "ab\x00c\r\nd", 'long' => str_repeat('x', 500), 'n' => 3, 'f' => 1.5, 'b' => true,
            'arr' => ['no'], 'obj' => new \stdClass(), 0 => 'numeric key', 'bad key' => 'x'];
        for ($i = 0; $i < 10; $i++) {
            $args['k' . $i] = $i;
        }
        $out = ErrorCodes::sanitizeArgs($args);
        $this->assertSame('abcd', $out['name']);
        $this->assertSame(200, strlen($out['long']));
        $this->assertSame(3, $out['n']);
        $this->assertSame(1.5, $out['f']);
        $this->assertSame(true, $out['b']);
        $this->assertFalse(isset($out['arr']) || isset($out['obj']) || isset($out[0]) || isset($out['bad key']));
        $this->assertSame(8, count($out), 'at most 8 args');
    }

    public function testBuiltinSubclassesCaughtByParentCatch(): void {
        $pairs = [
            [new WinterTypeError('x'), \TypeError::class],
            [new WinterValueError('x'), \ValueError::class],
            [new WinterInvalidArgumentException('x'), \InvalidArgumentException::class],
            [new WinterUnexpectedValueException('x'), \UnexpectedValueException::class],
            [new WinterLogicException('x'), \LogicException::class],
            [new WinterBadMethodCallException('x'), \BadMethodCallException::class],
            [new WinterOverflowException('x'), \OverflowException::class],
            [new WinterLengthException('x'), \LengthException::class],
            [new WinterOutOfBoundsException('x'), \OutOfBoundsException::class],
            [new WinterRuntimeException('x'), \RuntimeException::class],
            [new WinterJsonException('x'), \JsonException::class],
            [new WinterReflectionException('x'), \ReflectionException::class],
        ];
        foreach ($pairs as [$e, $parent]) {
            $this->assertTrue($e instanceof $parent, $e::class);
            $this->assertTrue($e instanceof CodedException, $e::class);
            $this->assertFalse($e instanceof WinterException, $e::class . ' must not widen catch (WinterException)');
            try {
                throw $e;
            } catch (\Throwable $caught) {
                $this->assertTrue($caught instanceof $parent);
            }
        }
    }

    public function testMigratedSitesCarryTheirCodesAndMessages(): void {
        try {
            TypeAssert::string(1);
            $this->assertTrue(false, 'TypeAssert::string(1) must throw');
        } catch (\TypeError $e) {
            $this->assertSame(TypeAssertError::TYPE_MISMATCH, ErrorCodes::of($e));
            $this->assertSame('Expected data type String, but got integer', $e->getMessage());
        }
        try {
            TypeCast::parseConfigValue('bool', 'maybe');
            $this->assertTrue(false, '"maybe" must not cast to bool');
        } catch (\UnexpectedValueException $e) {
            $this->assertSame(TypeAssertError::CAST_FAILED, ErrorCodes::of($e));
            $this->assertSame(['type' => 'boolean'], $e->getWinterMessageArgs());
        }
        try {
            JsonUtil::decodeArray('not json');
            $this->assertTrue(false, 'decodeArray must reject non-JSON');
        } catch (\JsonException $e) {
            $this->assertSame(BindError::INVALID_JSON, ErrorCodes::of($e));
            $this->assertSame('Invalid JSON string', $e->getMessage());
        }
        $this->assertSame('WINTER-PDBC-0007', ErrorCodes::codeOf(new CannotGetConnectionException('x')));
        $this->assertSame(McpError::DEFINITION, ErrorCodes::of(new McpDefinitionException('x')));
    }

    public function testForeignThrowableIsCore0001(): void {
        $this->assertSame(CoreError::FOREIGN, ErrorCodes::of(new \PDOException('x')));
        $this->assertSame('WINTER-CORE-0001', ErrorCodes::codeOf(new \TypeError('x')));
        $this->assertTrue(ErrorCodes::isUnspecific(CoreError::FOREIGN));
        $this->assertTrue(ErrorCodes::isUnspecific(AppError::UNCODED));
        $this->assertFalse(ErrorCodes::isUnspecific(WebError::NOT_FOUND));
    }

    public function testUnclassifiedAppHttpRestExceptionNotTranslatedAndCodeOmitted(): void {
        HttpStatus::init();
        $e = new OutOfStock(HttpStatus::$CONFLICT, 'Only 2 left');
        $this->assertSame(AppError::UNCODED, ErrorCodes::of($e));
        $this->assertFalse($e->hasExplicitWinterErrorCode(), 'an uncoded app message is never translated');
        $this->assertSame([], $e->getWinterMessageArgs());
        $this->assertSame('Only 2 left', $e->getMessage());
    }
}
