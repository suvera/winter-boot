<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** OpenAPI schema metadata of a DTO class (2.4+): title, description, example, or a full override. */
#[Attribute(Attribute::TARGET_CLASS)]
final class Schema implements StereoType {
    /**
     * @param array|null $schema the whole schema, used instead of the derived one
     * @param string|null $name components/schemas key, default the short class name
     */
    public function __construct(
        public string $title = '',
        public string $description = '',
        public mixed $example = null,
        public ?array $schema = null,
        public ?string $name = null,
    ) {
    }

    public function init(object $ref): void {
    }
}
