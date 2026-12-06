<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area I18N: Bundles and locales. Numbers are never reused or renumbered. */
enum I18nError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED = 'WINTER-I18N-0000';

    public function template(): string {
        return 'Unclassified i18n error';
    }
}
