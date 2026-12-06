<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\stereotype\Service;
use dev\winterframework\stereotype\validation\Validated;

#[Service]
class ValGreeter {
    #[Validated(clientError: true)]
    public function greet(#[SlowAvailable] string $name): string {
        return $name;
    }
}
