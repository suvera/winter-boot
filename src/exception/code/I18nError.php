<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area I18N: Bundles and locales. Numbers are never reused or renumbered. */
enum I18nError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED      = 'WINTER-I18N-0000';
    /** A winter.i18n.* key is unknown or has a wrong type or value. */
    case CONFIG_INVALID    = 'WINTER-I18N-0001';
    /** defaultLocale or a supportedLocales entry is not a valid locale tag. */
    case BAD_LOCALE_CONFIG = 'WINTER-I18N-0002';
    /** A message bundle file is too large, not a map, or has a bad key or value. */
    case BUNDLE_INVALID    = 'WINTER-I18N-0003';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified i18n error',
            self::CONFIG_INVALID => 'Invalid i18n configuration',
            self::BAD_LOCALE_CONFIG => 'Invalid locale "{locale}" in the i18n configuration',
            self::BUNDLE_INVALID => 'Invalid message bundle {file}',
        };
    }
}
