<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\headlessapp;

use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

/** Its group is not configured: a normal boot stops (HTTPCL-0012), a headless one builds no groups. */
#[HttpExchange(url: '/x', client: 'nowhere')]
interface UnconfiguredClient {
    #[GetExchange('/y')]
    public function get(): array;
}
