<?php
// Stand-ins for exception classes of designs 06 and 07 that have not landed
// yet: FailureClassifier matches them by class-name string, so the stubs
// carry exactly those names. Loaded only when the real classes are absent.
declare(strict_types=1);

namespace dev\winterframework\security\core\exception;

if (!class_exists(AccessDeniedException::class, false)) {
    class AccessDeniedException extends \dev\winterframework\exception\HttpRestException {
        public function __construct(int $status = 403) {
            parent::__construct(\dev\winterframework\web\problem\ErrorResponseException::httpStatus($status), 'denied');
        }
    }
}
if (!class_exists(AuthenticationRequiredException::class, false)) {
    class AuthenticationRequiredException extends \dev\winterframework\exception\HttpRestException {
        public function __construct(int $status = 401) {
            parent::__construct(\dev\winterframework\web\problem\ErrorResponseException::httpStatus($status), 'auth');
        }
    }
}

namespace dev\winterframework\resilience\circuitbreaker;

if (!class_exists(CallNotPermittedException::class, false)) {
    class CallNotPermittedException extends \RuntimeException implements \dev\winterframework\resilience\ResilienceRejection {
    }
}

namespace dev\winterframework\resilience\ratelimit;

if (!class_exists(RateLimitExceededException::class, false)) {
    class RateLimitExceededException extends \RuntimeException implements \dev\winterframework\resilience\ResilienceRejection {
    }
}
