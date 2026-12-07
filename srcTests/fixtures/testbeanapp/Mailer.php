<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\Service;

#[Service(name: 'mailer')]
class Mailer {
    public function send(): string {
        return 'real';
    }
}
