<?php
declare(strict_types=1);

namespace dev\winterframework\i18n;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use Throwable;

/**
 * The locale of the current request (2.4+). Stateless: the resolved
 * locale is cached on the request object (attribute "winter.locale"), so
 * it lives exactly as long as the request. Outside a request (CLI,
 * #[Scheduled], #[Async]) it is the default locale. With i18n off it is
 * always the default locale and no resolver runs.
 */
final class LocaleContext {
    use Wlf4p;

    public const REQUEST_ATTRIBUTE = 'winter.locale';

    private ?LocaleResolver $resolver;

    /** The application's "localeResolver" bean, looked up once; false = none. */
    private LocaleResolver|false|null $custom = null;

    public function __construct(
        private readonly I18nConfig $config,
        ?LocaleResolver $resolver = null,
        private readonly ?ApplicationContext $appCtx = null,
    ) {
        $this->resolver = $resolver ?? (in_array('header', $config->resolvers, true)
            ? new AcceptHeaderLocaleResolver($config->getSupportedLocales(), $config->acceptLanguageMaxLength,
                $config->acceptLanguageMaxEntries)
            : null);
    }

    public function isEnabled(): bool {
        return $this->config->enabled;
    }

    /** True when the locale depends on Accept-Language (responses then vary on it). */
    public function usesAcceptLanguage(): bool {
        return $this->config->enabled && $this->custom() === null && $this->resolver instanceof AcceptHeaderLocaleResolver;
    }

    /** Resolves once per request. */
    public function forRequest(HttpRequest $request): Locale {
        if (!$this->config->enabled) {
            return $this->getDefault();
        }
        $cached = $request->getAttribute(self::REQUEST_ATTRIBUTE);
        if ($cached instanceof Locale) {
            return $cached;
        }
        $locale = null;
        try {
            $found = ($this->custom() ?? $this->resolver)?->resolve($request);
            $locale = $found === null ? null : AcceptHeaderLocaleResolver::match($found, $this->getSupported());
        } catch (Throwable $e) {
            self::logWarning('LocaleResolver failed (' . $e::class . '); using the default locale');
        }
        $locale ??= $this->getDefault();
        $request->setAttribute(self::REQUEST_ATTRIBUTE, $locale);
        return $locale;
    }

    private function custom(): ?LocaleResolver {
        if ($this->custom === null) {
            $bean = null;
            try {
                $bean = $this->appCtx?->hasBeanByName('localeResolver') ? $this->appCtx->beanByName('localeResolver') : null;
            } catch (Throwable) {
            }
            $this->custom = $bean instanceof LocaleResolver ? $bean : false;
        }
        return $this->custom ?: null;
    }

    /** The current request's locale, or the default outside a request. */
    public function current(): Locale {
        $request = $this->appCtx?->getCurrentHttpRequest();
        return $request === null ? $this->getDefault() : $this->forRequest($request);
    }

    public function getDefault(): Locale {
        return $this->config->getDefaultLocale();
    }

    /** @return Locale[] */
    public function getSupported(): array {
        return $this->config->getSupportedLocales();
    }
}
