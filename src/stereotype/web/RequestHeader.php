<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web;

use Attribute;

/**
 * 2.4+: a request header sent by an #[HttpExchange] client method. An empty
 * name on an `array` or `HttpHeaders` parameter sends several headers. Client
 * side only in 2.4 (controllers keep #[RequestParam(source: 'header')]).
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class RequestHeader {
    public function __construct(public string $name = '', public bool $required = true) {
    }
}
