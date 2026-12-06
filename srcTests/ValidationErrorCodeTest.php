<?php

declare(strict_types=1);

namespace winterBootTests;

require_once __DIR__ . '/fixtures/validation/ValidationFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemFixtures.php';
require_once __DIR__ . '/fixtures/problem/ProblemApiFixtures.php';

use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\ValidError;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\test\error\ErrorCodeAssert;
use dev\winterframework\validation\ConstraintViolation;
use dev\winterframework\validation\ConstraintViolationException;
use dev\winterframework\validation\constraints\Pattern;
use dev\winterframework\validation\constraints\Range;
use dev\winterframework\validation\meta\ConstraintMetadataRegistry;
use dev\winterframework\validation\MethodConstraintViolationException;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;
use winterBootTests\Fixtures\Problem\PApiController;
use winterBootTests\Fixtures\Problem\PController;
use winterBootTests\Fixtures\Validation\VBadCodeDto;
use winterBootTests\Fixtures\Validation\VReusedCodeDto;
use winterBootTests\Support\DispatcherHarness;
use winterBootTests\Support\TestCase;

/** Doc 01 error codes (README P10, area VALID). */
final class ValidationErrorCodeTest extends TestCase {

    private function codeOf(callable $fn): ErrorCode {
        try {
            $fn();
        } catch (Throwable $e) {
            return ErrorCodes::of($e);
        }
        throw new \RuntimeException('nothing thrown');
    }

    public function testEveryExceptionHasSpecificCode(): void {
        ErrorCodeAssert::assertCatalog([ValidError::class], ['VALID']);
        $this->assertSame('WINTER-VALID-0001', ErrorCodes::codeOf(new ConstraintViolationException([])));
        $this->assertSame('WINTER-VALID-0002', ErrorCodes::codeOf(new MethodConstraintViolationException([], 'A::b')));
        $this->assertSame(ValidError::INVALID_PATTERN, $this->codeOf(fn() => new Pattern('/(unclosed/')));
        $this->assertSame(ValidError::INVALID_PATTERN, $this->codeOf(fn() => new Pattern('/abc/e')));
        ConstraintMetadataRegistry::clear();
        $this->assertSame(ValidError::INVALID_CONSTRAINT_CODE, $this->codeOf(fn() => ConstraintMetadataRegistry::forClass(VBadCodeDto::class)));
        $this->assertSame(ValidError::INVALID_CONSTRAINT_CODE, $this->codeOf(fn() => ConstraintMetadataRegistry::forClass(VReusedCodeDto::class)));
        $this->assertSame(ValidError::INVALID_CONSTRAINT_DECLARATION, $this->codeOf(fn() => new Range(min: 5, max: 1)));
        foreach ([ConstraintViolationException::class, MethodConstraintViolationException::class] as $cls) {
            $this->assertFalse(ErrorCodes::isUnspecific(ErrorCodes::defaultOf($cls)), $cls);
        }
        $this->assertSame('Validation failed', ValidError::VALIDATION_FAILED->title());
        $this->assertSame('{count} field(s) are invalid', ValidError::VALIDATION_FAILED->template());
    }

    public function testOverflowPathVariableCodeIsWeb0011(): void {
        $spy = new class implements ErrorController {
            public ?Throwable $seen = null;
            public function handleError(HttpRequest $request, ResponseEntity $response, HttpStatus $status, ?Throwable $t = null): void {
                $this->seen = $t;
                $response->withStatus($status);
            }
        };
        $h = new DispatcherHarness([PController::class, PApiController::class], [], [], $spy);
        $h->call('GET', '/pd/items/99999999999999999999');
        $this->assertSame(WebError::PARAM_INVALID, ErrorCodes::of($spy->seen));
        $this->assertSame(['name' => 'id'], $spy->seen->getWinterMessageArgs());
    }

    public function testTopLevelCodeAndConstraintCodesSeparate(): void {
        // The top-level error code and the per-violation constraint code are
        // separate vocabularies; the body member is doc 15 slice B.
        $e = new ConstraintViolationException([new ConstraintViolation('name', 'body', 'NotBlank', 'must not be blank')]);
        $this->assertSame(ValidError::VALIDATION_FAILED, ErrorCodes::of($e));
        $this->assertSame('NotBlank', $e->getViolations()[0]->code);
        $this->assertFalse(ErrorCodes::isFrameworkCode('NotBlank'));
    }
}
