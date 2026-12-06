<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TXN: Transactions. Numbers are never reused or renumbered. */
enum TxnError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED         = 'WINTER-TXN-0000';
    case TRANSACTION_FAILED   = 'WINTER-TXN-0001';
    case USAGE                = 'WINTER-TXN-0002';
    case ILLEGAL_STATE        = 'WINTER-TXN-0003';
    case NESTED_NOT_SUPPORTED = 'WINTER-TXN-0004';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified transaction error',
            self::TRANSACTION_FAILED => 'Transaction failed',
            self::USAGE => 'Invalid transaction usage',
            self::ILLEGAL_STATE => 'Illegal transaction state',
            self::NESTED_NOT_SUPPORTED => 'Nested transactions are not supported',
        };
    }
}
