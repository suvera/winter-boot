<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\exception\WinterException;
use dev\winterframework\exception\code\ValidError;

/**
 * Service-layer violation from #[Validated] (clientError: false). Not an
 * HttpRestException: through a controller it answers 500 with no detail,
 * so parameter names of internal services never reach clients.
 */
class MethodConstraintViolationException extends WinterException {
    protected const DEFAULT_ERROR_CODE = ValidError::METHOD_ARGUMENTS_INVALID;

    /**
     * @param ConstraintViolation[] $violations
     * @param string $method "Class::method" of the #[Validated] method
     */
    public function __construct(private array $violations, private string $method) {
        parent::__construct('Invalid arguments for ' . $method);
    }

    /** @return ConstraintViolation[] */
    public function getViolations(): array {
        return $this->violations;
    }

    /** "Class::method" of the #[Validated] method that rejected its arguments. */
    public function getMethod(): string {
        return $this->method;
    }
}
