<?php
declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\exception\code\AppError;
use dev\winterframework\exception\code\CodedException;
use dev\winterframework\exception\code\WebError;
use dev\winterframework\i18n\Locale;
use dev\winterframework\i18n\LocaleContext;
use dev\winterframework\i18n\MessageSource;
use dev\winterframework\validation\ConstraintViolation;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\problem\ErrorResponse;
use Throwable;

/**
 * A developer-built ErrorResponse is never translated.
 *
 * Translates error texts with winter.i18n (2.4+, doc 15 §6.8). Only a coded
 * 4xx or a deliberate 5xx is translated, and only when a bundle has its
 * code: otherwise the text stays exactly as before. An uncoded application
 * exception (WINTER-APP-0000) and an unexpected 5xx are never translated.
 * Stateless; one instance serves every request.
 */
final class ErrorLocalizer {

    public function __construct(
        private readonly MessageSource $messages,
        private readonly LocaleContext $locales,
    ) {
    }

    /** The request's locale; the response varies on Accept-Language when the header decides it. */
    public function localeFor(HttpRequest $request, ResponseEntity $response): Locale {
        if ($this->locales->usesAcceptLanguage()) {
            $response->getHeaders()->mergeVary(HttpHeaders::ACCEPT_LANGUAGE);
        }
        return $this->locales->forRequest($request);
    }

    /** @return array{0: string, 1: Locale}|null the translated message of the error, or null to keep the text */
    public function message(ErrorCodeBody $coded, ?Throwable $t, Locale $locale): ?array {
        if (!self::translatable($coded) || $t instanceof ErrorResponse) {
            return null;
        }
        $args = $t instanceof CodedException ? $t->getWinterMessageArgs() : [];
        return self::complete($this->messages->translate($coded->code, $args, $locale));
    }

    /** @return array{0: string, 1: Locale}|null the translated "<code>.title" */
    public function title(ErrorCodeBody $coded, ?Throwable $t, Locale $locale): ?array {
        return self::translatable($coded) && !$t instanceof ErrorResponse
            ? $this->messages->translate($coded->code . '.title', [], $locale) : null;
    }

    /**
     * @param ConstraintViolation[] $violations
     * @return array{0: ConstraintViolation[], 1: ?Locale} the violations, translated where a bundle has their key
     */
    public function violations(array $violations, Locale $locale): array {
        $answered = null;
        $out = [];
        foreach ($violations as $v) {
            $hit = $v->messageKey === null ? null : self::complete($this->messages->translate($v->messageKey, $v->messageArgs, $locale));
            if ($hit !== null) {
                $answered ??= $hit[1];
                $v = $v->withMessage($hit[0]);
            }
            $out[] = $v;
        }
        return [$out, $answered];
    }

    public static function contentLanguage(ResponseEntity $response, ?Locale $answered): void {
        if ($answered !== null) {
            $response->getHeaders()->set(HttpHeaders::CONTENT_LANGUAGE, $answered->toTag());
        }
    }

    /**
     * A translation that still shows a {placeholder} (its args were not
     * given) is dropped, so the old text stays.
     */
    private static function complete(?array $hit): ?array {
        return $hit !== null && preg_match('/\{[A-Za-z][A-Za-z0-9_]*\}/', $hit[0]) === 1 ? null : $hit;
    }

    private static function translatable(ErrorCodeBody $coded): bool {
        return $coded->clientVisible && $coded->code !== AppError::UNCODED->value && $coded->code !== WebError::UNCLASSIFIED->value;
    }
}
