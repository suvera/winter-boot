<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\exception\code\WebError;

/**
 * A request parameter or body could not be bound (400). The legacy error
 * body shows the unchanged legacy message; problem details build their
 * detail from the kind and the code-side parameter name only.
 */
class BadRequestBindingException extends HttpRestException implements FrameworkProblemSource {
    protected const DEFAULT_ERROR_CODE = WebError::BAD_REQUEST;

    /**
     * @param string|null $name parameter wire name or PHP parameter name (from code)
     * @param string $legacyMessage the message the legacy error body shows
     */
    public function __construct(
        private BindingErrorKind $kind,
        private ?string $name,
        string $legacyMessage,
        ?\Throwable $previous = null
    ) {
        if (!isset(HttpStatus::$BAD_REQUEST)) {
            HttpStatus::init();
        }
        parent::__construct(HttpStatus::$BAD_REQUEST, $legacyMessage, $previous);
        $this->withWinterErrorCode(self::codeOf($kind), $name === null ? [] : ['name' => $name]);
    }

    /** The error code of a binding kind (doc 02 §6.3); the class default WINTER-WEB-0015 is for unknown causes. */
    public static function codeOf(BindingErrorKind $kind): WebError {
        return match ($kind) {
            BindingErrorKind::ParamMissing => WebError::PARAM_MISSING,
            BindingErrorKind::ParamInvalid => WebError::PARAM_INVALID,
            BindingErrorKind::BodyInvalidJson => WebError::BODY_INVALID_JSON,
            BindingErrorKind::BodyBinding => WebError::BODY_BINDING,
            BindingErrorKind::MissingParameter => WebError::MISSING_PARAMETER,
        };
    }

    public function getKind(): BindingErrorKind {
        return $this->kind;
    }

    public function getName(): ?string {
        return $this->name;
    }

    public function getSlug(): string {
        return FrameworkProblem::BAD_REQUEST;
    }

    public function getProblemDetail(): ?string {
        return match ($this->kind) {
            BindingErrorKind::ParamMissing, BindingErrorKind::MissingParameter =>
                'Required parameter "' . $this->name . '" is missing',
            BindingErrorKind::ParamInvalid => 'Parameter "' . $this->name . '" has an invalid value',
            BindingErrorKind::BodyInvalidJson => 'The request body is not valid JSON',
            BindingErrorKind::BodyBinding => 'The request body does not match the expected structure',
        };
    }

    public function getExtensions(): array {
        return match ($this->kind) {
            BindingErrorKind::ParamMissing, BindingErrorKind::MissingParameter, BindingErrorKind::ParamInvalid =>
                $this->name === null ? [] : ['parameter' => $this->name],
            default => [],
        };
    }
}
