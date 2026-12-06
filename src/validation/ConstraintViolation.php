<?php
declare(strict_types=1);

namespace dev\winterframework\validation;

use JsonSerializable;

/**
 * One failed constraint. Carries the field path, its location, the stable
 * code and the rendered message template: never the rejected value.
 */
final class ConstraintViolation implements JsonSerializable {

    /**
     * @param string $field "email", "items[2].sku", "page"
     * @param string $in "body" | "query" | "post" | "path" | "header" | "cookie" | "param" (service method)
     * @param string $code "NotBlank", "Length", "Pattern", custom
     * @param string $message rendered template, never contains the value
     */
    public function __construct(
        public readonly string $field,
        public readonly string $in,
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /** @return array{field: string, in: string, code: string, message: string} */
    public function jsonSerialize(): array {
        return [
            'field' => $this->field,
            'in' => $this->in,
            'code' => $this->code,
            'message' => $this->message,
        ];
    }
}
