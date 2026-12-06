<?php

declare(strict_types=1);

namespace winterBootTests;

use dev\winterframework\core\web\error\BadRequestBindingException;
use dev\winterframework\core\web\error\BindingErrorKind;
use dev\winterframework\core\web\error\MethodNotAllowedException;
use dev\winterframework\core\web\error\NotFoundProblemException;
use dev\winterframework\core\web\error\UnsupportedMediaTypeException;
use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\ErrorCodes;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;
use winterBootTests\Support\TestCase;

/**
 * Doc 02 error codes (README P10, area WEB). The `code` and `incidentId`
 * body members are doc 15 slice B; this pins the codes they will carry.
 */
final class ProblemDetailCodeTest extends TestCase {

    public function testBindingKindCodes(): void {
        $expected = [
            'param_missing' => 'WINTER-WEB-0010', 'param_invalid' => 'WINTER-WEB-0011',
            'body_invalid_json' => 'WINTER-WEB-0012', 'body_binding' => 'WINTER-WEB-0013',
            'missing_parameter' => 'WINTER-WEB-0014',
        ];
        foreach (BindingErrorKind::cases() as $kind) {
            $e = new BadRequestBindingException($kind, 'limit', 'legacy');
            $this->assertSame($expected[$kind->value], ErrorCodes::codeOf($e), $kind->value);
            $this->assertSame('legacy', $e->getMessage());
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame(['name' => 'limit'], (new BadRequestBindingException(BindingErrorKind::ParamMissing, 'limit', 'm'))->getWinterMessageArgs());
        $this->assertSame([], (new BadRequestBindingException(BindingErrorKind::BodyBinding, null, 'm'))->getWinterMessageArgs());
        $this->assertSame(WebError::BAD_REQUEST, ErrorCodes::defaultOf(BadRequestBindingException::class), 'unexpected cause → 0015');
    }

    public function testEveryExceptionHasSpecificCode(): void {
        $this->assertSame(WebError::NOT_FOUND, ErrorCodes::of(new NotFoundProblemException('GET', '/x', 'm')));
        $this->assertSame(WebError::METHOD_NOT_ALLOWED, ErrorCodes::defaultOf(MethodNotAllowedException::class));
        $this->assertSame(WebError::UNSUPPORTED_MEDIA_TYPE, ErrorCodes::defaultOf(UnsupportedMediaTypeException::class));
        foreach ([NotFoundProblemException::class, MethodNotAllowedException::class,
                     UnsupportedMediaTypeException::class, BadRequestBindingException::class] as $cls) {
            $this->assertFalse(ErrorCodes::isUnspecific(ErrorCodes::defaultOf($cls)), $cls);
        }
        try {
            ProblemDetail::forStatus(404)->withProperty('status', 1);
            $this->assertTrue(false, 'reserved name must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(WebError::INVALID_PROBLEM_DETAIL, ErrorCodes::of($e));
        }
        try {
            ProblemDetail::forStatus(404)->withType('relative/path');
            $this->assertTrue(false, 'relative type must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('WINTER-WEB-0020', ErrorCodes::codeOf($e));
        }
        $this->assertSame(AppError::UNCODED, ErrorCodes::of(new ErrorResponseException(ProblemDetail::forStatus(409))),
            'an application-authored problem without a code');
    }
}
