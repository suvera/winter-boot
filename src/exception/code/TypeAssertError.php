<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area TYPE: TypeAssert, type/ and bombok/ (not named TypeError, to avoid confusion with the built-in). Numbers are never reused or renumbered. */
enum TypeAssertError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED           = 'WINTER-TYPE-0000';
    case TYPE_MISMATCH          = 'WINTER-TYPE-0001';
    case NUMBER_OUT_OF_RANGE    = 'WINTER-TYPE-0002';
    case VALUE_EMPTY            = 'WINTER-TYPE-0003';
    case KEY_MISSING            = 'WINTER-TYPE-0004';
    case VALUE_NULL             = 'WINTER-TYPE-0005';
    case CAST_FAILED            = 'WINTER-TYPE-0006';
    case INTEGER_OUT_OF_RANGE   = 'WINTER-TYPE-0007';
    case EMPTY_LIST_IMMUTABLE   = 'WINTER-TYPE-0008';
    case DATA_METHOD_NOT_FOUND  = 'WINTER-TYPE-0009';
    case DATA_SETTER_ARGUMENTS  = 'WINTER-TYPE-0010';
    case DATA_SETTER_TYPE       = 'WINTER-TYPE-0011';
    case DATA_GETTER_ARGUMENTS  = 'WINTER-TYPE-0012';
    case DATE_PARSE_FAILED      = 'WINTER-TYPE-0013';
    case STATE_ASSERTION_FAILED = 'WINTER-TYPE-0014';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified type error',
            self::TYPE_MISMATCH => 'Unexpected data type',
            self::NUMBER_OUT_OF_RANGE => 'The number is out of the expected range',
            self::VALUE_EMPTY => 'The value cannot be empty',
            self::KEY_MISSING => 'A required array key is missing',
            self::VALUE_NULL => 'The value cannot be null',
            self::CAST_FAILED => 'Expected a {type}',
            self::INTEGER_OUT_OF_RANGE => 'Integer out of range',
            self::EMPTY_LIST_IMMUTABLE => 'Items cannot be added to an EmptyList',
            self::DATA_METHOD_NOT_FOUND => 'The #[Data] class has no such method',
            self::DATA_SETTER_ARGUMENTS => 'A #[Data] setter takes exactly one argument',
            self::DATA_SETTER_TYPE => 'The #[Data] setter got a value of the wrong type',
            self::DATA_GETTER_ARGUMENTS => 'A #[Data] getter takes no arguments',
            self::DATE_PARSE_FAILED => 'Could not parse the date',
            self::STATE_ASSERTION_FAILED => 'State assertion failed',
        };
    }
}
