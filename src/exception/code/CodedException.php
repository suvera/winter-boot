<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** A throwable that carries a stable error code (2.4+). */
interface CodedException extends \Throwable {

    /** Never null: the explicit code, else the class default (static::DEFAULT_ERROR_CODE). */
    public function getWinterErrorCode(): ErrorCode;

    /** True when the throw site set the code. */
    public function hasExplicitWinterErrorCode(): bool;

    /** @return array<string, string|int|float|bool> sanitized template args */
    public function getWinterMessageArgs(): array;
}
