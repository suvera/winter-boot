<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area BIND: ObjectCreator and JSON mapping. Numbers are never reused or renumbered. */
enum BindError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED               = 'WINTER-BIND-0000';
    case OBJECT_CREATE_FAILED       = 'WINTER-BIND-0001';
    case LIST_ITEM_TYPE             = 'WINTER-BIND-0002';
    case PROPERTY_SET_FAILED        = 'WINTER-BIND-0003';
    case VALUE_TYPE_MISMATCH        = 'WINTER-BIND-0004';
    case INVALID_JSON               = 'WINTER-BIND-0005';
    case REQUIRED_PROPERTY_MISSING  = 'WINTER-BIND-0006';
    case LIST_EXPECTED              = 'WINTER-BIND-0007';
    case INVALID_JSON_PROPERTY      = 'WINTER-BIND-0008';
    case PROPERTY_VALIDATION_FAILED = 'WINTER-BIND-0009';
    case PROPERTY_NOT_NULLABLE      = 'WINTER-BIND-0010';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified binding error',
            self::OBJECT_CREATE_FAILED => 'Could not create the object',
            self::LIST_ITEM_TYPE => 'The list property got an item of the wrong type',
            self::PROPERTY_SET_FAILED => 'Could not set the property',
            self::VALUE_TYPE_MISMATCH => 'The value cannot be assigned to the declared type',
            self::INVALID_JSON => 'Invalid JSON string',
            self::REQUIRED_PROPERTY_MISSING => 'A required property is missing',
            self::LIST_EXPECTED => 'The property accepts a list of values only',
            self::INVALID_JSON_PROPERTY => 'Invalid #[JsonProperty] on the property',
            self::PROPERTY_VALIDATION_FAILED => 'The property value failed validation',
            self::PROPERTY_NOT_NULLABLE => 'The property cannot be null',
        };
    }
}
