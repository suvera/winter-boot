<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

interface PaymentGateway {
    public function charge(int $cents): string;
}
