<?php

declare(strict_types=1);

namespace dev\winterframework\core\web\error;

use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\ResponseRenderer;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\stereotype\Autowired;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;
use dev\winterframework\web\problem\ErrorResponse;
use dev\winterframework\web\problem\ErrorResponseException;
use dev\winterframework\web\problem\ProblemDetail;
use dev\winterframework\web\problem\ProblemDetailCustomizer;
use dev\winterframework\web\problem\ProblemDetailsConfig;
use Throwable;

/**
 * Renders every error as RFC 9457 `application/problem+json`
 * (`winter.web.problemdetails.enabled: true`, 2.4+).
 *
 * A singleton serving every request of the worker: it keeps only the
 * renderer, the immutable config and bean references, never the request,
 * problem or exception (a customizer may yield mid-call).
 *
 * Subclass it and override buildProblem() to change the mapping; the
 * call is `$this->buildProblem()`, so the override is always used.
 */
class ProblemDetailErrorController implements ErrorController {
    use Wlf4p;

    public const CUSTOMIZER_BEAN = 'problemDetailCustomizer';
    public const METRIC = 'http_error_responses';
    private const MAX_DETAIL = 300;

    #[Autowired]
    protected ?ResponseRenderer $renderer = null;

    #[Autowired]
    protected ?ApplicationContext $appCtx = null;

    protected ?ProblemDetailsConfig $config = null;

    /** false = looked up, none registered. */
    private ProblemDetailCustomizer|false|null $customizer = null;

    /**
     * Both arguments are beans (the framework registers ProblemDetailsConfig),
     * so an application subclass bean is autowired like any component;
     * tests pass them directly.
     */
    public function __construct(?ResponseRenderer $renderer = null, ?ProblemDetailsConfig $config = null,
                                ?ErrorBodyConfig $errorBody = null) {
        $this->renderer = $renderer;
        $this->config = $config;
        $this->errorBody = $errorBody;
    }

    protected ?ErrorBodyConfig $errorBody = null;

    /** The config given, else the framework's ErrorBodyConfig bean (a subclass that passed only two arguments). */
    protected function errorBodyConfig(): ?ErrorBodyConfig {
        if ($this->errorBody === null && $this->appCtx?->hasBeanByClass(ErrorBodyConfig::class)) {
            $this->errorBody = $this->appCtx->beanByClass(ErrorBodyConfig::class);
        }
        return $this->errorBody;
    }

    /** Uses $customizer instead of looking up the "problemDetailCustomizer" bean (null = look it up). */
    public function setCustomizer(?ProblemDetailCustomizer $customizer): void {
        $this->customizer = $customizer;
    }

    public function handleError(
        HttpRequest $request,
        ResponseEntity $response,
        HttpStatus $status,
        ?Throwable $t = null
    ): void {
        $problem = $this->buildProblem($status, $t, $request);

        // 2.4+: code and incidentId extension members, before the customizer
        // so it sees (and may change) the final values (doc 15 §6.8).
        $bodyConfig = $this->errorBodyConfig();
        $localizer = $t instanceof ErrorResponse ? null : $bodyConfig?->localizer;
        $includeCode = ErrorBodyConfig::includeCode($bodyConfig);
        // Resolved once: an unexpected 5xx logs exactly one incident id.
        $coded = $includeCode || $localizer !== null
            ? ErrorCodeBody::resolve($problem->getStatus(), $t, $request, $includeCode) : null;
        if ($localizer !== null) {
            $this->localize($localizer, $coded, $problem, $t, $request, $response);
        }
        if ($includeCode) {
            if (!array_key_exists('code', $problem->getProperties())) {
                $problem->withProperty('code', $coded->code);
            }
            if ($coded->incidentId !== null && !array_key_exists('incidentId', $problem->getProperties())) {
                $problem->withProperty('incidentId', $coded->incidentId);
            }
            if ($coded->clientVisible && $problem->getStatus() >= 500 && $problem->getDetail() === null
                && $t !== null && !$t instanceof ErrorResponse) {
                // A deliberate 5xx (a 503 rejection) keeps its fixed, generic message.
                $problem->withDetail(self::safeDetail($t->getMessage()));
            }
        }

        $customizer = $this->customizer();
        if ($customizer !== null) {
            try {
                // A copy: a customizer that fails halfway leaves the original intact.
                $problem = $customizer->customize(clone $problem, $request, $t);
            } catch (Throwable $e) {
                self::logException($e, 'ProblemDetailCustomizer failed; sending the original problem');
            }
        }

        $code = $problem->getStatus();
        if ($code < 400 || $code > 599) {
            $problem = new ProblemDetail(500, instance: $problem->getInstance());
            $code = 500;
            if (ErrorBodyConfig::includeCode($this->errorBodyConfig())) {
                $coded = ErrorCodeBody::resolve(500, null, $request);
                $problem->withProperty('code', $coded->code)->withProperty('incidentId', $coded->incidentId);
            }
        }

        try {
            $json = json_encode($problem, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            self::logWarning('Problem details could not be encoded (' . $e::class . '); sending the bare problem');
            $json = (string)json_encode(
                ['type' => $problem->getType(), 'title' => ProblemDetail::reasonPhrase($code), 'status' => $code],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
        }

        $response->withStatus(ErrorResponseException::httpStatus($code));
        $response->withContentType(MediaType::APPLICATION_PROBLEM_JSON);
        $response->setBody($json);
        $this->recordMetric($code, $this->metricTypeLabel($problem, $t), self::metricCodeLabel($problem));

        $this->renderer()->renderAndExit($response, $request);
    }

    /**
     * Maps an error to its problem (design 02 §5.3). 5xx detail comes only
     * from an application-built ProblemDetail; framework 4xx detail from
     * structured data; app HttpRestException 4xx keep their message with
     * control characters stripped.
     */
    protected function buildProblem(HttpStatus $status, ?Throwable $t, HttpRequest $request): ProblemDetail {
        $config = $this->config();

        if ($t instanceof ErrorResponse) {
            // Never mutate the exception's own object.
            $problem = clone $t->getBody();
        } else if ($t instanceof FrameworkProblemSource && $t instanceof HttpRestException) {
            $slug = $t->getSlug();
            $type = $config->typeFor($slug);
            $problem = new ProblemDetail(
                $t->getStatus()->getValue(),
                $type,
                $type === ProblemDetail::ABOUT_BLANK ? null : FrameworkProblem::title($slug),
                self::safeDetail($t->getProblemDetail()),
                null,
                $t->getExtensions()
            );
        } else if ($t instanceof HttpRestException) {
            $code = $t->getStatus()->getValue();
            $problem = new ProblemDetail($code, detail: $code < 500 ? self::safeDetail($t->getMessage()) : null);
        } else {
            $code = $status->getValue();
            $problem = new ProblemDetail(($code >= 400 && $code <= 599) ? $code : 500);
        }

        if ($config->includeInstance && $problem->getInstance() === null) {
            $problem->withInstance(self::instanceOf($request->getUri()));
        }
        if ($config->includeTimestamp && !array_key_exists('timestamp', $problem->getProperties())) {
            $problem->withProperty('timestamp', gmdate('Y-m-d\TH:i:s\Z'));
        }
        return $problem;
    }

    /** 2.4+ winter.i18n: title, detail and field messages in the request's locale, where a bundle has them. */
    private function localize(ErrorLocalizer $localizer, ErrorCodeBody $coded, ProblemDetail $problem, ?Throwable $t,
                              HttpRequest $request, ResponseEntity $response): void {
        $locale = $localizer->localeFor($request, $response);
        $answered = null;
        $title = $localizer->title($coded, $t, $locale);
        if ($title !== null) {
            $problem->withTitle($title[0]);
            $answered = $title[1];
        }
        $detail = $localizer->message($coded, $t, $locale);
        if ($detail !== null) {
            $problem->withDetail(self::safeDetail($detail[0]));
            $answered ??= $detail[1];
        }
        if ($t instanceof \dev\winterframework\validation\ConstraintViolationException
            && array_key_exists('errors', $problem->getProperties())) {
            [$violations, $fields] = $localizer->violations($t->getViolations(), $locale);
            $problem->withProperty('errors', array_map(fn($v) => $v->jsonSerialize(), $violations));
            $answered ??= $fields;
        }
        ErrorLocalizer::contentLanguage($response, $answered);
    }

    /** Control characters stripped, invalid UTF-8 replaced, at most 300 characters. */
    public static function safeDetail(?string $detail): ?string {
        if ($detail === null) {
            return null;
        }
        $detail = mb_scrub($detail, 'UTF-8');
        $detail = (string)preg_replace('/[\x00-\x1F\x7F]+/u', '', $detail);
        return mb_strlen($detail, 'UTF-8') > self::MAX_DETAIL
            ? mb_substr($detail, 0, self::MAX_DETAIL, 'UTF-8')
            : $detail;
    }

    /**
     * The `instance` member: the request path without the query string,
     * sanitized, with a leading "/" and percent-encoded (valid %XX
     * escapes kept, a lone "%" becomes %25).
     */
    public static function instanceOf(string $uri): string {
        $q = strpos($uri, '?');
        if ($q !== false) {
            $uri = substr($uri, 0, $q);
        }
        $path = '/' . ltrim(DispatcherServlet::sanitizeUriForError($uri), '/');
        return (string)preg_replace_callback(
            "~%[0-9A-Fa-f]{2}|[^A-Za-z0-9\\-._\\~!$&'()*+,;=:@/]~",
            fn(array $m) => strlen($m[0]) === 3 ? $m[0] : sprintf('%%%02X', ord($m[0])),
            $path
        );
    }

    /**
     * The bounded `type` label of the error metric: the framework slug when
     * the problem still has the framework type, "about:blank", or "custom"
     * for any other (app-defined) type URI.
     */
    public function metricTypeLabel(ProblemDetail $problem, ?Throwable $t): string {
        if ($t instanceof FrameworkProblemSource && !$t instanceof ErrorResponse
            && $problem->getType() === $this->config()->typeFor($t->getSlug())
        ) {
            return $t->getSlug();
        }
        return $problem->getType() === ProblemDetail::ABOUT_BLANK ? ProblemDetail::ABOUT_BLANK : 'custom';
    }

    protected function config(): ProblemDetailsConfig {
        if ($this->config === null) {
            $this->config = $this->appCtx !== null
                ? ProblemDetailsConfig::fromApplicationContext($this->appCtx)
                : new ProblemDetailsConfig(true);
        }
        return $this->config;
    }

    protected function renderer(): ResponseRenderer {
        if ($this->renderer === null && $this->appCtx !== null) {
            $this->renderer = $this->appCtx->beanByClass(ResponseRenderer::class);
        }
        return $this->renderer;
    }

    /** The "problemDetailCustomizer" bean, looked up on first use. */
    protected function customizer(): ?ProblemDetailCustomizer {
        if ($this->customizer === null) {
            // Assigned once, after the lookup: a bean creation that yields must
            // not let a concurrent error see "none" in between (it looks up too).
            $found = false;
            try {
                if ($this->appCtx !== null && $this->appCtx->hasBeanByName(self::CUSTOMIZER_BEAN)) {
                    $bean = $this->appCtx->beanByName(self::CUSTOMIZER_BEAN);
                    if ($bean instanceof ProblemDetailCustomizer) {
                        $found = $bean;
                    } else {
                        self::logWarning('Bean "' . self::CUSTOMIZER_BEAN . '" does not implement '
                            . ProblemDetailCustomizer::class . '; it is ignored');
                    }
                }
            } catch (Throwable $e) {
                self::logException($e, 'Could not resolve the ' . self::CUSTOMIZER_BEAN . ' bean');
            }
            $this->customizer ??= $found;
        }
        return $this->customizer === false ? null : $this->customizer;
    }

    /**
     * The bounded `error_code` label: a framework code as is, "app" for any
     * other code (application codes are not bounded by the framework),
     * "none" without one.
     */
    public static function metricCodeLabel(ProblemDetail $problem): string {
        $code = $problem->getProperties()['code'] ?? null;
        if (!is_string($code) || $code === '') {
            return 'none';
        }
        return \dev\winterframework\exception\code\ErrorCodes::isFrameworkCode($code) ? $code : 'app';
    }

    private function recordMetric(int $code, string $type, string $errorCode): void {
        try {
            if ($this->appCtx !== null && $this->appCtx->hasBeanByClass(PrometheusMetricRegistry::class)) {
                $this->appCtx->beanByClass(PrometheusMetricRegistry::class)
                    ->incr(self::METRIC, ['status' => (string)$code, 'type' => $type, 'error_code' => $errorCode]);
            }
        } catch (Throwable $e) {
            self::logDebug('Could not record the error metric: ' . $e::class);
        }
    }
}
