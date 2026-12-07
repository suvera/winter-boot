<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

final class OrderLine {
    public function __construct(public readonly string $sku, public readonly int $qty) {
    }
}
