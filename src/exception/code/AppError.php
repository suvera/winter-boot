<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area APP: Codes for application throwables that carry no code of their own. Numbers are never reused or renumbered. */
enum AppError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCODED = 'WINTER-APP-0000';

    public function template(): string {
        return 'Request failed';
    }
}
