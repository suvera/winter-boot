<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TYPE: TypeAssert, type/ and bombok/ (not named TypeError, to avoid confusion with the built-in). Numbers are never reused or renumbered. */
enum TypeAssertError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-TYPE-0000';

    public function template(): string {
        return 'Unclassified type error';
    }
}
