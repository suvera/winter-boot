<?php

declare(strict_types=1);

namespace dev\winterframework\web\problem;

use dev\winterframework\web\http\HttpRequest;

/**
 * Optional bean named "problemDetailCustomizer": the last chance to adjust
 * or map a problem before ProblemDetailErrorController sends it. It is a
 * singleton serving every request of the worker: keep it stateless.
 */
interface ProblemDetailCustomizer {
    /**
     * Return the problem to send (may be $problem itself). Its status is
     * the response status. Must not throw: on an exception the original
     * problem is sent.
     */
    public function customize(ProblemDetail $problem, HttpRequest $request, ?\Throwable $cause): ProblemDetail;
}
