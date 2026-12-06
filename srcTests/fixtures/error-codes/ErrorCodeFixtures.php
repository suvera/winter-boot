<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\ErrorCodes;

use dev\winterframework\exception\code\ErrorCode;
use dev\winterframework\exception\code\ErrorCodeDefaults;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\stereotype\ErrorCodes;

#[ErrorCodes]
enum ShopError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case ORDER_NOT_FOUND = 'SHOP-ORDER-0001';

    public function template(): string {
        return 'Order {id} does not exist';
    }
}

/** A module enum in the reserved REDIS area. */
enum RedisFixtureError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-REDIS-0000';
    case DOWN = 'WINTER-REDIS-0001';

    public function template(): string {
        return 'Redis unavailable';
    }
}

/** Reuses a core code. */
enum DuplicateFixtureError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case DUP = 'WINTER-WEB-0001';

    public function template(): string {
        return 'dup';
    }
}

/** An application enum using the framework prefix. */
enum WinterPrefixFixtureError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case X = 'WINTER-SHOP-0001';

    public function template(): string {
        return 'x';
    }
}

/** An application enum that looks like an audit id. */
enum AuditIdFixtureError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case X = 'WB-2-0001';

    public function template(): string {
        return 'x';
    }
}

/** An application exception without a code of its own. */
class OutOfStock extends HttpRestException {
}
