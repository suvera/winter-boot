<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\Service;

#[Service]
class PaymentGatewayImpl implements PaymentGateway {
    public static int $built = 0;

    public function __construct() {
        self::$built++;
    }

    public function charge(int $cents): string {
        return 'real:' . $cents;
    }
}
