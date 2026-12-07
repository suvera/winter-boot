<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\httpclientswooleapp;

use dev\winterframework\stereotype\web\client\GetExchange;
use dev\winterframework\stereotype\web\client\HttpExchange;

#[HttpExchange(client: 'self')]
interface SelfClient {
    #[GetExchange('/hcs/slow')]
    public function slow(): array;
}
