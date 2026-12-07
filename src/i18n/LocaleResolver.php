<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use dev\winterframework\web\http\HttpRequest;

/**
 * Picks the locale of a request (2.4+). Register a bean named
 * "localeResolver" to replace the configured one. The result is matched
 * against winter.i18n.supportedLocales; null or an unsupported locale
 * means the default locale.
 */
interface LocaleResolver {
    /** Must not throw. */
    public function resolve(HttpRequest $request): ?Locale;
}
