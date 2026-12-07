<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\openapi;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** OpenAPI tag of every operation in a controller (class) or of one operation (method) (2.4+). */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Tag implements StereoType {
    public function __construct(public string $name, public string $description = '') {
    }

    public function init(object $ref): void {
    }
}
