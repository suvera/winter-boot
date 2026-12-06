<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area XML: paxb/ XML mapping. Numbers are never reused or renumbered. */
enum XmlError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-XML-0000';

    public function template(): string {
        return 'Unclassified XML error';
    }
}
