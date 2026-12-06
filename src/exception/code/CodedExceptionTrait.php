<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * The CodedException implementation every framework throwable uses. The
 * using class declares `protected const DEFAULT_ERROR_CODE`. All state is
 * private, so a subclass property of the same name never collides.
 */
trait CodedExceptionTrait {
    private ?ErrorCode $winterErrorCode = null;
    /** @var array<string, string|int|float|bool> */
    private array $winterMessageArgs = [];

    /**
     * Sets the code and its template args. The message (getMessage()) and the
     * int code (getCode()) are NOT changed. Args are sanitized: scalars only,
     * control characters stripped, strings capped at 200 characters, at most
     * 8 args (ErrorCodes::sanitizeArgs()).
     */
    public function withWinterErrorCode(ErrorCode $code, array $args = []): static {
        $this->winterErrorCode = $code;
        $this->winterMessageArgs = ErrorCodes::sanitizeArgs($args);
        return $this;
    }

    public function getWinterErrorCode(): ErrorCode {
        return $this->winterErrorCode ?? static::DEFAULT_ERROR_CODE;
    }

    public function hasExplicitWinterErrorCode(): bool {
        return $this->winterErrorCode !== null;
    }

    public function getWinterMessageArgs(): array {
        return $this->winterMessageArgs;
    }
}
