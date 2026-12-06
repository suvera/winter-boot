<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\Component;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailCustomizer;
use Swoole\Coroutine;

/**
 * Yields mid-customization (only used when problem details are on), then
 * records the path of the request it was called for.
 */
#[Component('problemDetailCustomizer')]
class YieldingProblemCustomizer implements ProblemDetailCustomizer {
    public function customize(ProblemDetail $problem, HttpRequest $request, ?\Throwable $cause): ProblemDetail {
        if (Coroutine::getCid() > 0) {
            Coroutine::sleep(0.005);
        }
        return $problem->withProperty('seenPath', $request->getUri());
    }
}
