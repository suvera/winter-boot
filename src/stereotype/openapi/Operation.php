<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** OpenAPI operation metadata (2.4+); everything left out is derived. */
#[Attribute(Attribute::TARGET_METHOD)]
final class Operation implements StereoType {
    /**
     * @param string $summary short text; default the PHPDoc summary
     * @param string $description long text; default the rest of the PHPDoc before tags
     * @param string|null $operationId default derived; must be unique in a document
     * @param string[] $tags default the controller's #[Tag] or its short name minus "Controller"
     * @param bool $deprecated also set by a PHP #[\Deprecated] attribute on the method
     * @param bool $hidden leave this operation out of every document
     */
    public function __construct(
        public string $summary = '',
        public string $description = '',
        public ?string $operationId = null,
        public array $tags = [],
        public bool $deprecated = false,
        public bool $hidden = false,
    ) {
    }

    public function init(object $ref): void {
    }
}
