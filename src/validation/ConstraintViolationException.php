<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use dev\winterframework\core\web\error\FrameworkProblem;
use dev\winterframework\core\web\error\FrameworkProblemSource;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\exception\code\ValidError;

/**
 * Validation failed on client input: 400, message "Validation failed"
 * (constant, never data). The field list is in getViolations().
 */
class ConstraintViolationException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = ValidError::VALIDATION_FAILED;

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

    public function getSlug(): string {
        return FrameworkProblem::VALIDATION_FAILED;
    }

    public function getProblemDetail(): ?string {
        return count($this->violations) . ' field(s) are invalid';
    }

    /** Problem extensions: the same `errors` (and `truncated`) as the legacy body. */
    public function getExtensions(): array {
        $ext = ['errors' => array_map(fn(ConstraintViolation $v) => $v->jsonSerialize(), $this->violations)];
        if ($this->truncated) {
            $ext['truncated'] = true;
        }
        return $ext;
    }
}
