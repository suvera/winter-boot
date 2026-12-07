<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\testbeanapp;

use dev\winterframework\stereotype\test\TestBean;

#[TestBean(replaces: QuoteClient::class, name: 'quotes')]
class FakeQuoteClient implements QuoteClient {
    public function price(): int {
        return 42;
    }
}
