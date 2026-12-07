<?php
declare(strict_types=1);

namespace dev\winterframework\stereotype\web;

use Attribute;

/** 2.4+: a cookie sent by an #[HttpExchange] client method (client side only in 2.4). */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class CookieValue {
    public function __construct(public string $name = '', public bool $required = true) {
    }
}
