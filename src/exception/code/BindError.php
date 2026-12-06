<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area BIND: ObjectCreator and JSON mapping. Numbers are never reused or renumbered. */
enum BindError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-BIND-0000';

    public function template(): string {
        return 'Unclassified binding error';
    }
}
