<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;

/** Describes a request parameter in OpenAPI beyond its type (2.4+). */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Param {
    public function __construct(
        public string $description = '',
        public mixed $example = null,
        public bool $deprecated = false,
    ) {
    }
}
