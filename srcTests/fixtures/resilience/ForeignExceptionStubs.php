<?php
// Stand-ins for exception classes of design 06 that are not in core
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

