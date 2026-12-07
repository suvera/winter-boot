<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\Service;

#[Service(name: 'greeter')]
class Greeter {
    public function greet(): string {
        return 'real';
    }
}
