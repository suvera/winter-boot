<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\eventsapp;

enum OrderStatus: string {
    case NEW = 'new';
    case PAID = 'paid';
}
