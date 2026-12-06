<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area ATTR: Attribute and stereotype validation at boot. Numbers are never reused or renumbered. */
enum AttrError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-ATTR-0000';

    public function template(): string {
        return 'Unclassified attribute error';
    }
}
