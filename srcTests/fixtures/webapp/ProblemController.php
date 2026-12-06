<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;

#[RestController]
class ProblemController {
    /** Each request throws a problem carrying its own number. */
    #[GetMapping(path: '/pdx/{n}')]
    public function numbered(#[PathVariable] int $n): array {
        throw new ErrorResponseException(ProblemDetail::forStatus(409)->withProperty('n', $n));
    }
}
