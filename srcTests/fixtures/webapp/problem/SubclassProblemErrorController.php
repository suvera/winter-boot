<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp\problem;

use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\stereotype\Component;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\problem\ProblemDetail;

/** The documented subclass path: an application errorController bean overriding buildProblem(). */
#[Component('errorController')]
class SubclassProblemErrorController extends ProblemDetailErrorController {
    protected function buildProblem(HttpStatus $status, ?\Throwable $t, HttpRequest $request): ProblemDetail {
        return parent::buildProblem($status, $t, $request)->withProperty('service', 'fixture');
    }
}
