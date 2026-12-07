<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\i18napp;

use dev\winterframework\stereotype\Component;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailCustomizer;
use Throwable;

/** Records the detail it sees: translation runs before the customizer. */
#[Component(name: 'problemDetailCustomizer')]
class I18nProblemCustomizer implements ProblemDetailCustomizer {
    public function customize(ProblemDetail $problem, HttpRequest $request, ?Throwable $cause): ProblemDetail {
        return $problem->withProperty('seenDetail', $problem->getDetail());
    }
}
