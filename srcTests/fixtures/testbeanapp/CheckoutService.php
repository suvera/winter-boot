<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\Service;

#[Service]
class CheckoutService {
    public static int $built = 0;
    #[Autowired]
    public PaymentGateway $gateway;
    #[Autowired]
    public QuoteClient $quotes;
    #[Autowired]
    public Greeter $greeter;

    public function __construct() {
        self::$built++;
    }
}
