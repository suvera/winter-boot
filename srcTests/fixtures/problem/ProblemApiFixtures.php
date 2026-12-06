<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Problem;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailCustomizer;

/** Routes throwing application-built problems (2.4 API). */
#[RestController]
class PApiController {
    #[GetMapping(path: '/pa/funds')]
    public function funds(): array {
        throw new ErrorResponseException(
            ProblemDetail::forStatusAndDetail(409, 'Your balance is too low for this withdrawal.')
                ->withType('https://api.example.com/problems/insufficient-funds')
                ->withTitle('Insufficient funds')
                ->withProperty('balance', 30),
            ['Retry-After' => '120']
        );
    }

    #[GetMapping(path: '/pa/crlf')]
    public function crlf(): array {
        throw new ErrorResponseException(
            ProblemDetail::forStatus(429),
            ['X-A' => "a\r\nsecret-value", 'Retry-After' => '5']
        );
    }

    #[GetMapping(path: '/pa/maint')]
    public function maintenance(): array {
        throw new ErrorResponseException(ProblemDetail::forStatusAndDetail(503, 'Maintenance until 10:00 UTC'));
    }

    #[GetMapping(path: '/pa/n/{n}')]
    public function numbered(#[PathVariable] int $n): array {
        throw new ErrorResponseException(ProblemDetail::forStatus(409)->withProperty('n', $n));
    }
}

/** Records what it saw; optionally mutates and then throws. */
final class PSpyCustomizer implements ProblemDetailCustomizer {
    public int $calls = 0;
    public ?\Throwable $cause = null;

    public function __construct(private ?\Closure $fn = null) {
    }

    public function customize(ProblemDetail $problem, HttpRequest $request, ?\Throwable $cause): ProblemDetail {
        $this->calls++;
        $this->cause = $cause;
        return $this->fn === null ? $problem : ($this->fn)($problem, $request, $cause);
    }
}
