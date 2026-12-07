<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * Area TEST: test boots and test doubles (doc 09). Only the boot and
 * bean-override errors are allocated; 0001, 0002 and 0009-0011 belonged to
 * the dropped test client and stay unused. Numbers are never reused.
 */
enum TestError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                  = 'WINTER-TEST-0000';
    case ALREADY_BOOTED                = 'WINTER-TEST-0003';
    case BOOT_INSIDE_SERVER            = 'WINTER-TEST-0004';
    case CORE_BEAN_NOT_REPLACEABLE     = 'WINTER-TEST-0005';
    case OVERRIDE_INVALID              = 'WINTER-TEST-0006';
    case MODULE_HOLDS_REPLACED_BEAN    = 'WINTER-TEST-0007';
    case TEST_DOUBLES_OUTSIDE_TEST_BOOT = 'WINTER-TEST-0008';
    case NOT_BOOTED                    = 'WINTER-TEST-0012';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified test boot error',
            self::ALREADY_BOOTED => 'A test application context was already booted with other arguments',
            self::BOOT_INSIDE_SERVER => 'A test application cannot boot inside a running server',
            self::CORE_BEAN_NOT_REPLACEABLE => 'A framework core bean cannot be replaced by a test double',
            self::OVERRIDE_INVALID => 'Invalid test bean override',
            self::MODULE_HOLDS_REPLACED_BEAN => 'A module already built a bean that a test double replaces',
            self::TEST_DOUBLES_OUTSIDE_TEST_BOOT => 'Test doubles found outside a WinterTestApplication boot',
            self::NOT_BOOTED => 'No test application context was booted in this process',
        };
    }
}
