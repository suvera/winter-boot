<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\webapp;

use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodeDefaults;
use dev\winterframework\stereotype\ErrorCodes;

/** An application error-code enum, found by the scanner through #[ErrorCodes]. */
#[ErrorCodes]
enum FixtureErrorCodes: string implements ErrorCode {
    use ErrorCodeDefaults;

    case ORDER_NOT_FOUND = 'WBFIX-ORDER-0001';
    case OUT_OF_STOCK = 'WBFIX-ORDER-0002';

    public function template(): string {
        return match ($this) {
            self::ORDER_NOT_FOUND => 'Order {id} does not exist',
            self::OUT_OF_STOCK => 'Only {left} item(s) left',
        };
    }
}
