<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web\client;

use Attribute;
use dev\winterframework\stereotype\StereoType;

/** 2.4+: streaming options of an #[HttpExchange] method returning StreamExchangeResult. */
#[Attribute(Attribute::TARGET_METHOD)]
final class StreamExchange implements StereoType {
    /** @param string $decoder 'raw' | 'sse' | 'ndjson' | a StreamDecoder subclass with a no-argument constructor */
    public function __construct(public string $decoder = 'raw') {
    }

    public function init(object $ref): void {
    }
}
