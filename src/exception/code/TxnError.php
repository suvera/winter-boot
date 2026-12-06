<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TXN: Transactions. Numbers are never reused or renumbered. */
enum TxnError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-TXN-0000';

    public function template(): string {
        return 'Unclassified transaction error';
    }
}
