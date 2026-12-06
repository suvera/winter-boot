<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area XML: paxb/ XML mapping. Numbers are never reused or renumbered. */
enum XmlError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED      = 'WINTER-XML-0000';
    case BINDING_FAILED    = 'WINTER-XML-0001';
    case NODE_BIND_MISSING = 'WINTER-XML-0002';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified XML error',
            self::BINDING_FAILED => 'XML binding failed',
            self::NODE_BIND_MISSING => 'The XML node binding does not exist',
        };
    }
}
