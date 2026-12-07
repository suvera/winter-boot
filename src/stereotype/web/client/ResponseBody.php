<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web\client;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** 2.4+: body type of an #[HttpExchange] method returning ResponseEntity: a class, or a PHPDoc type such as "list<Repo>". */
#[Attribute(Attribute::TARGET_METHOD)]
final class ResponseBody implements StereoType {
    public function __construct(public string $type) {
    }

    public function init(object $ref): void {
    }
}
