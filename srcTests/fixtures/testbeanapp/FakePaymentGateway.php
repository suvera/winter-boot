<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\Autowired;
use dev\winterframework\stereotype\test\TestBean;
use dev\winterframework\test\ResettableTestBean;

/** Built by the container, so its own #[Autowired] works. */
#[TestBean(replaces: PaymentGateway::class)]
class FakePaymentGateway implements PaymentGateway, ResettableTestBean {
    /** @var int[] */
    public array $charges = [];
    #[Autowired]
    public Greeter $greeter;

    public function charge(int $cents): string {
        $this->charges[] = $cents;
        return 'fake:' . $cents;
    }

    public function reset(): void {
        $this->charges = [];
    }
}
