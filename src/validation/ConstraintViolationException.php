<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;

/**
 * Validation failed on client input: 400, message "Validation failed"
 * (constant, never data). The field list is in getViolations().
 */
class ConstraintViolationException extends HttpRestException {

    /** @param ConstraintViolation[] $violations */
    public function __construct(private array $violations, private bool $truncated = false) {
        if (!isset(HttpStatus::$BAD_REQUEST)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$BAD_REQUEST, 'Validation failed');
    }

    /** @return ConstraintViolation[] */
    public function getViolations(): array {
        return $this->violations;
    }

    public function isTruncated(): bool {
        return $this->truncated;
    }

    /** "field: message; field: message" (paths and templates only). */
    public function describe(): string {
        return implode('; ', array_map(
            fn(ConstraintViolation $v) => $v->field . ': ' . $v->message,
            $this->violations
        ));
    }
}
