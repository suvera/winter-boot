<?php

declare(strict_types=1);

namespace dev\winterframework\core\web;

use dev\winterframework\exception\code\WebError;

use dev\winterframework\exception\code\ErrorCodeSettings;

use dev\winterframework\resilience\ratelimit\RateLimiterRegistry;
use dev\winterframework\resilience\ratelimit\RateLimitExceededException;
use dev\winterframework\resilience\shedding\LoadShedder;
use dev\winterframework\resilience\shedding\LoadSheddingException;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\core\web\route\VersionedMatch;
use dev\winterframework\core\web\route\VersionedRequestMappingRegistry;
use dev\winterframework\web\version\ApiVersion;
use dev\winterframework\web\version\ApiVersionHeaders;
use dev\winterframework\web\version\ApiVersioning;
use dev\winterframework\web\version\InvalidApiVersionException;
use dev\winterframework\web\version\MissingApiVersionException;
use dev\winterframework\web\version\NotAcceptableApiVersionException;
use dev\winterframework\web\version\SemanticApiVersionParser;
use dev\winterframework\web\version\UnsupportedApiVersionException;
use dev\winterframework\resilience\ResilienceRejection;
use dev\winterframework\core\aop\AopExecutionContext;
use dev\winterframework\core\aop\NativeAopDriver;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\System;
use dev\winterframework\core\web\config\InterceptorRegistry;
use dev\winterframework\core\web\cors\CorsPolicy;
use dev\winterframework\core\web\error\BadRequestBindingException;
use dev\winterframework\core\web\error\BindingErrorKind;
use dev\winterframework\core\web\error\DefaultErrorController;
use dev\winterframework\core\web\error\MethodNotAllowedException;
use dev\winterframework\core\web\error\NotFoundProblemException;
use dev\winterframework\core\web\error\ProblemDetailErrorController;
use dev\winterframework\core\web\error\UnsupportedMediaTypeException;
use dev\winterframework\core\web\error\ErrorController;
use dev\winterframework\core\web\route\RequestMappingRegistry;
use dev\winterframework\exception\HttpRestException;
use dev\winterframework\exception\NullPointerException;
use dev\winterframework\exception\WinterException;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\reflection\ObjectCreator;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\stereotype\web\CrossOrigin;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\util\BeanFinderTrait;
use dev\winterframework\util\JsonUtil;
use dev\winterframework\util\log\Wlf4p;
use dev\winterframework\validation\ConstraintViolation;
use dev\winterframework\validation\DefaultValidator;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\problem\ResponseHeadersSource;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\http\StreamingBody;
use dev\winterframework\web\HttpRequestDispatcher;
use dev\winterframework\web\MediaType;
use ReflectionNamedType;
use Throwable;

/**
 * Front controller for HTTP requests.
 *
 * Resolves the incoming request to a controller endpoint (see
 * {@see RequestMappingRegistry}), binds request data to the endpoint
 * arguments, drives method-level AOP advice around the invocation, and
 * renders the outcome. Controller beans carry no interception, so AOP
 * attributes on endpoints are executed here rather than through advice.
 * Any uncaught failure is mapped to an error response via the
 * {@see ErrorController}.
 */
class DispatcherServlet implements HttpRequestDispatcher {
    /** 2.4+: resolved on first dispatch; false = no rate limit declared. */
    private RateLimiterRegistry|false|null $rateLimits = null;
    private LoadShedder|false|null $shedder = null;


    /** Request attribute (2.4+): the {@see MatchedRequestMapping} of the route, set before interceptors run; absent when no route matched. */
    public const ATTR_ROUTE = 'winter.web.route';
    /** Request attribute (2.4+): the routing path ({@see routingPath()}), set on every request before interceptors run. */
    public const ATTR_ROUTING_PATH = 'winter.web.routingPath';
    /** 2.4+: the request's API version (ApiVersion|null); set only on paths with versioned endpoints. */
    public const ATTR_API_VERSION = 'winter.apiVersion';
    /** 2.4+: on an InternalHttpRequest (MCP REST tools), the id of the exact mapping to run. */
    public const ATTR_INTERNAL_MAPPING_ID = 'winter.internal.mappingId';
    /** Request attribute (2.4+): set on WebSocket handshakes only, to the handshake's routing path. */
    public const ATTR_WEBSOCKET_PATH = 'winter.web.websocket.path';
    use Wlf4p;
    use BeanFinderTrait;

    protected ErrorController $errorController;
    private ?CorsPolicy $corsPolicy = null;
    /**
     * Effective CORS policy per route id: a pure function of the route's
     * attributes, bounded by the number of routes (not per-request state).
     *
     * @var array<string, CorsPolicy|false>
     */
    private array $routeCorsPolicies = [];
    /** Stateless validator (configuration only), resolved on first use. */
    private ?DefaultValidator $validator = null;

    /**
     * @param RequestMappingRegistry $mappingRegistry Resolves URIs to endpoint mappings.
     * @param ApplicationContextData $ctxData Shared container data (interceptor registries, AOP registry).
     * @param ApplicationContext $appCtx Bean source for controllers and infrastructure beans.
     */
    public function __construct(
        protected RequestMappingRegistry $mappingRegistry,
        protected ApplicationContextData $ctxData,
        protected ApplicationContext $appCtx
    ) {
    }

    /**
     * Lazily resolves the error controller bean on first use.
     */
    private function initialize(): void {
        if (!isset($this->errorController)) {
            $this->errorController = $this->findBean(
                $this->appCtx,
                'errorController',
                ErrorController::class,
                DefaultErrorController::class
            );
            $this->corsPolicy = CorsPolicy::fromProperties($this->ctxData->getPropertyContext());
        }
    }

    /**
     * Builds a fresh request from the PHP runtime (superglobals, input
     * stream). Used for classic SAPIs and tests; Swoole callers pass a
     * SwooleRequest instead.
     *
     * @return HttpRequest
     */
    protected function initHttpRequest(): HttpRequest {
        return new HttpRequest();
    }

    /**
     * Entry point for one HTTP exchange.
     *
     * Binds the given (or newly created) request/response as the current
     * request on the application context, routes it, and always unbinds
     * afterwards — even when routing fails. Unknown URIs yield 404, any
     * failure inside routing yields 500, both rendered by the error
     * controller.
     *
     * @param HttpRequest|null $request Current request; created when omitted.
     * @param ResponseEntity|null $response Response to fill; created when omitted.
     */
    public function dispatch(?HttpRequest $request = null, ?ResponseEntity $response = null): void {
        $this->initialize();
        $serverPath = $this->ctxData->getPropertyContext()->get('server.context-path', '/');
        $serverPath = isset($serverPath) ? trim($serverPath, '/') : '';

        if (!$request) {
            $request = $this->initHttpRequest();
        }
        if (!$response) {
            $response = new ResponseEntity();
        }

        // Restore, don't clear: an in-process dispatch (e.g. an MCP tool
        // call) runs inside another request, which must stay bound after.
        $outerRequest = $this->appCtx->getCurrentHttpRequest();
        $outerResponse = $this->appCtx->getCurrentHttpResponse();
        $this->appCtx->setCurrentHttpRequest($request);
        $this->appCtx->setCurrentHttpResponse($response);
        try {
            $this->doDispatch($request, $response, $serverPath, microtime(true));
        } finally {
            $this->appCtx->setCurrentHttpRequest($outerRequest);
            $this->appCtx->setCurrentHttpResponse($outerResponse);
        }
    }

    /**
     * Runs a WebSocket upgrade request through the HTTP pipeline, so the
     * handshake is authenticated exactly like a normal request.
     *
     * 1. $precheck($uri) validates the upgrade (handler path, Origin,
     *    headers) and returns the refusal as an exception, or null.
     *    A refusal renders through the error controller (404, 403, 400).
     * 2. App-level preHandle() interceptors; a veto renders the
     *    interceptor's response (e.g. 401) and nothing is upgraded.
     * 3. postHandle(), so headers and cookies interceptors add (a refreshed
     *    session cookie) go out with the 101 response.
     * 4. $accept($uri) sends the 101 response and opens the connection
     *    (onOpen runs here, with the interceptors' context still bound).
     *    It sets the response status to 101 when it sends it; a failure
     *    before that renders a 500 instead.
     * 5. afterCompletion() once.
     *
     * The request is bound as the current request throughout, as dispatch() does.
     *
     * @param callable(string): ?HttpRestException $precheck
     * @param callable(string): void $accept
     */
    public function dispatchHandshake(
        HttpRequest $request,
        ResponseEntity $response,
        callable $precheck,
        callable $accept
    ): void {
        $this->initialize();
        $serverPath = $this->ctxData->getPropertyContext()->get('server.context-path', '/');
        $serverPath = isset($serverPath) ? trim($serverPath, '/') : '';
        $startTime = microtime(true);

        $outerRequest = $this->appCtx->getCurrentHttpRequest();
        $outerResponse = $this->appCtx->getCurrentHttpResponse();
        $this->appCtx->setCurrentHttpRequest($request);
        $this->appCtx->setCurrentHttpResponse($response);
        try {
            $this->logRequestReceived($request);
            $routingPath = self::routingPath($request->getUri(), $serverPath);
            $uri = self::stripContextPath(trim((string)strtok($request->getUri(), '?'), '/'), $serverPath);
            $request->setAttribute(self::ATTR_ROUTING_PATH, $routingPath);
            $request->setAttribute(self::ATTR_WEBSOCKET_PATH, $routingPath);
            $registry = $this->ctxData->getInterceptorRegistry();
            $accepting = false;
            try {
                $refusal = $precheck($uri);
                if ($refusal !== null) {
                    self::logInfo('WebSocket handshake [' . self::sanitizeUriForError($uri) . '] refused with '
                        . $refusal->getStatus()->getValue());
                    $this->handleError($request, $response, $refusal->getStatus(), $refusal, $startTime);
                    return;
                }
                if (!$this->preHandle($registry, $request, $response)) {
                    try {
                        $this->afterCompletion($registry, $request, $response);
                    } catch (Throwable $e) {
                        self::logException($e);
                    }
                    /** @var ResponseRenderer $renderer */
                    $renderer = $this->appCtx->beanByClass(ResponseRenderer::class);
                    $renderer->render($response, $request);
                    $this->logRequestCompleted($request, $response, $startTime);
                    return;
                }
                $this->postHandle($registry, $request, $response);
                $accepting = true;
                $accept($uri);
            } catch (Throwable $t) {
                // $accept sets status 101 when it sends the switch: after that
                // the connection is a WebSocket and no error can be rendered.
                if ($accepting && $response->getStatus()->getValue() === 101) {
                    self::logException($t);
                    try {
                        $this->afterCompletion($registry, $request, $response, $t);
                    } catch (Throwable $e) {
                        self::logException($e);
                    }
                    return;
                }
                self::logException($t);
                $this->handleError($request, $response, HttpStatus::$INTERNAL_SERVER_ERROR, $t, $startTime);
                return;
            }
            try {
                $this->afterCompletion($registry, $request, $response);
            } catch (Throwable $e) {
                self::logException($e);
            }
            $this->logRequestCompleted($request, $response, $startTime);
        } finally {
            $this->appCtx->setCurrentHttpRequest($outerRequest);
            $this->appCtx->setCurrentHttpResponse($outerResponse);
        }
    }

    /**
     * Routes one bound exchange: strips the context path, matches a route
     * (404 when none matches), and delegates to the endpoint invocation.
     * Failures inside the endpoint bubble up to dispatch() as 500. Runs
     * with the request/response bound as current on the context.
     *
     * @param HttpRequest $request Current request.
     * @param ResponseEntity $response Response to fill.
     * @param mixed $serverPath Configured context path prefix to strip.
     * @throws
     */
    protected function doDispatch(
        HttpRequest $request,
        ResponseEntity $response,
        mixed $serverPath,
        ?float $startTime = null
    ): void {
        // Arrival trace: logged instantly, before routing or rendering.
        $this->logRequestReceived($request);

        $uri = self::stripContextPath(trim($request->getUri(), '/'), $serverPath);
        // 2.4+ (README P3): the string routing matches, for path-matching
        // interceptors (security rules, rate limits); set before any of them.
        $request->setAttribute(self::ATTR_ROUTING_PATH, self::routingPath($request->getUri(), (string)$serverPath));

        $versionError = null;
        $versioning = $this->apiVersioning();
        try {
            $versioned = false;
            $stripped = false;
            $rawVersion = null;
            if ($versioning !== null) {
                [$uri, $versioned, $stripped, $rawVersion] = $this->versionedPath($request, $uri, $versioning);
                if ($stripped) {
                    $request->setAttribute(self::ATTR_ROUTING_PATH, self::routingPath($uri, ''));
                }
            }
            if ($this->answerPreflight($request, $response, $uri, $startTime, $versioning, $rawVersion, $stripped)) {
                return;
            }
            $internalId = ($versioning !== null && $request instanceof InternalHttpRequest)
                ? $request->getAttribute(self::ATTR_INTERNAL_MAPPING_ID) : null;
            if (is_string($internalId)) {
                // MCP REST tool: exactly its mapping; no version is read from the request.
                /** @var VersionedRequestMappingRegistry $registry */
                $registry = $this->mappingRegistry;
                $matchedRoute = $registry->findMappingById($uri, $request->getMethod(), $internalId);
                $apiVersion = $matchedRoute?->getMapping()->getApiVersion()?->version;
                $request->setAttribute(self::ATTR_API_VERSION, $apiVersion);
                ApiVersionHeaders::applyDeprecation($response, $versioning, $apiVersion);
            } else if ($versioned) {
                [$matchedRoute, $versionError] = $this->matchVersioned($request, $response, $uri, $rawVersion, $stripped, $versioning);
            } else {
                $matchedRoute = $this->mappingRegistry->find($uri, $request->getMethod());
            }
            if ($matchedRoute !== null) {
                $request->setAttribute(self::ATTR_ROUTE, $matchedRoute);
            }
            // Up front so error responses carry the CORS headers too.
            ($matchedRoute !== null ? $this->routeCorsPolicy($matchedRoute) : $this->corsPolicy)
                ?->applyToResponse($request, $response);
        } catch (Throwable $t) {
            self::logException($t);
            $this->handleError($request, $response, HttpStatus::$INTERNAL_SERVER_ERROR, $t, $startTime);
            return;
        }

        // 2.4+ winter.resilience.shedding: an overloaded worker refuses before any other work.
        $shedder = $this->shedder();
        $shedCounted = false;
        if ($shedder !== null) {
            try {
                $shedCounted = $shedder->check($request, $matchedRoute);
            } catch (LoadSheddingException $t) {
                // No line per shed request (thousands a second under overload): the shedder
                // logs when a worker starts and stops shedding, and counts load_shed_requests.
                $this->handleError($request, $response, HttpStatus::$SERVICE_UNAVAILABLE, $t, $startTime);
                return;
            }
        }

        // 2.4+ winter.resilience.ratelimit.global: before the 404, so URI scanning is counted too.
        $rateLimits = $this->rateLimits();
        if ($rateLimits !== null && $rateLimits->hasGlobal()) {
            try {
                $rateLimits->checkGlobal($request, $matchedRoute);
            } catch (RateLimitExceededException $t) {
                $this->logRejection($request, $uri, $t);
                $this->handleError($request, $response, HttpStatus::$TOO_MANY_REQUESTS, $t, $startTime);
                return;
            }
        }

        // 2.4+ API versioning: a malformed, unsupported, missing or unavailable version.
        if ($versionError !== null) {
            $this->logRejection($request, $uri, $versionError);
            $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, $versionError, $startTime);
            return;
        }

        if ($matchedRoute === null) {
            // WB-2.1-04: $uri is attacker-controlled; never log/echo it raw.
            $safeUri = self::sanitizeUriForError($uri);
            // 2.4+ winter.web.strictStatusCodes: the path exists for other methods -> 405 + Allow.
            $allowed = $this->isStrictStatusCodes()
                ? $this->allowedMethodsFor($uri, $versioning !== null ? $this->quietVersion($request, $versioning, $rawVersion ?? null) : null)
                : [];
            if ($allowed !== []) {
                self::logInfo('Request method not allowed for ' . $safeUri . ' (405)');
                $this->handleError(
                    $request,
                    $response,
                    HttpStatus::$METHOD_NOT_ALLOWED,
                    new MethodNotAllowedException($request->getMethod(), $allowed),
                    $startTime
                );
                return;
            }
            // A client error, not a server failure: INFO keeps scanners' noise out of ERROR.
            self::logInfo('Could not find Requested URI [' . $request->getMethod() . '] ' . $safeUri);
            $this->handleError(
                $request,
                $response,
                HttpStatus::$NOT_FOUND,
                new NotFoundProblemException(
                    $request->getMethod(),
                    ProblemDetailErrorController::instanceOf($uri),
                    'Could not find Requested URI [' . $request->getMethod() . ']' . $safeUri
                ),
                $startTime
            );
            return;
        }

        // In flight until routeRequest() returns (a stream counts until it ends). Only requests
        // subject to shedding count: not internal dispatches, actuator routes or excluded paths.
        $shedStart = $shedCounted ? $shedder->enter() : null;
        try {
            $this->routeRequest($matchedRoute, $request, $response, $startTime);
        } catch (Throwable $t) {
            if (self::isExpectedRejection($t)) {
                $this->logRejection($request, $uri, $t);
            } else {
                self::logException($t);
            }
            $this->handleError(
                $request,
                $response,
                HttpStatus::$INTERNAL_SERVER_ERROR,
                $t,
                $startTime
            );
            return;
        } finally {
            if ($shedStart !== null) {
                $shedder->leave($shedStart);
            }
        }
    }

    /** The API versioning config when the registry versions routes and it is on (2.4+). */
    private function apiVersioning(): ?ApiVersioning {
        return $this->mappingRegistry instanceof VersionedRequestMappingRegistry
            ? $this->mappingRegistry->getApiVersioning()
            : null;
    }

    /**
     * Step 3 of API versioning: is the path versioned, and (path strategy)
     * which segment carries the version. An unstripped match wins, and the
     * segment is removed only when the rest has a versioned endpoint, so no
     * route gets a new URL.
     *
     * @return array{0: string, 1: bool, 2: bool, 3: ?string} routed path, versioned, stripped, raw version
     */
    private function versionedPath(HttpRequest $request, string $uri, ApiVersioning $versioning): array {
        /** @var VersionedRequestMappingRegistry $registry */
        $registry = $this->mappingRegistry;
        $method = CorsPolicy::isPreflight($request)
            ? (string)$request->getFirstHeader(HttpHeaders::ACCESS_CONTROL_REQUEST_METHOD)
            : $request->getMethod();
        $path = (string)strtok($uri, '?');
        if (str_starts_with($uri, '?')) {
            $path = '';
        }
        if ($versioning->getStrategy() === ApiVersioning::PATH) {
            $split = ApiVersioning::splitPathVersion($path, $versioning->getIndex());
            if ($split !== null && $registry->find($path, $method) === null
                && $registry->hasVersionedCandidate($split[1], $method)) {
                return [$split[1], true, true, $split[0]];
            }
        }
        if (!$registry->hasVersionedCandidate($path, $method)) {
            return [$uri, false, false, null];
        }
        return [$uri, true, false, $versioning->rawVersion($request)];
    }

    /**
     * Steps 5-10 of API versioning on a versioned path: Vary, parse, support
     * check, deprecation headers, match. The raw value is never echoed.
     *
     * @return array{0: ?MatchedRequestMapping, 1: ?HttpRestException}
     */
    private function matchVersioned(
        HttpRequest $request,
        ResponseEntity $response,
        string $uri,
        ?string $raw,
        bool $versionedOnly,
        ApiVersioning $versioning
    ): array {
        /** @var VersionedRequestMappingRegistry $registry */
        $registry = $this->mappingRegistry;
        ApiVersionHeaders::applyVary($response, $versioning);
        $request->setAttribute(self::ATTR_API_VERSION, null);
        if ($raw === null) {
            $version = $versioning->getDefaultVersion();
        } else {
            $version = SemanticApiVersionParser::tryParse($raw);
            if ($version === null) {
                return [null, new InvalidApiVersionException()];
            }
            if (!$versioning->isSupported($version)) {
                return [null, new UnsupportedApiVersionException($versioning->getSupportedStrings())];
            }
        }
        $request->setAttribute(self::ATTR_API_VERSION, $version);
        ApiVersionHeaders::applyDeprecation($response, $versioning, $version);
        $found = $registry->findVersioned($uri, $request->getMethod(), $version, $versionedOnly);
        return match ($found->outcome) {
            VersionedMatch::MATCH => [$found->match, null],
            VersionedMatch::MISSING_VERSION => [null, new MissingApiVersionException()],
            VersionedMatch::NOT_ACCEPTABLE => [null, new NotAcceptableApiVersionException($versioning->getSupportedStrings())],
            default => [null, null],
        };
    }

    /**
     * The version a miss computes `Allow` with (strict 405): the request's
     * version when valid and supported, else the default. Raises nothing.
     */
    private function quietVersion(HttpRequest $request, ApiVersioning $versioning, ?string $raw): ?ApiVersion {
        $raw ??= $versioning->rawVersion($request);
        $v = $raw !== null ? SemanticApiVersionParser::tryParse($raw) : null;
        return ($v !== null && $versioning->isSupported($v)) ? $v : $versioning->getDefaultVersion();
    }

    /** Re-applies the version headers after a returned ResponseEntity was merged (idempotent). */
    private function reapplyVersionHeaders(HttpRequest $request, ResponseEntity $response): void {
        $versioning = $this->apiVersioning();
        if ($versioning === null || !$request->hasAttribute(self::ATTR_API_VERSION)) {
            return;
        }
        $version = $request->getAttribute(self::ATTR_API_VERSION);
        if (!($request instanceof InternalHttpRequest && $request->hasAttribute(self::ATTR_INTERNAL_MAPPING_ID))) {
            ApiVersionHeaders::applyVary($response, $versioning);
        }
        ApiVersionHeaders::applyDeprecation($response, $versioning, $version instanceof ApiVersion ? $version : null);
    }

    /**
     * CORS preflight (`winter.web.cors.*` and `#[CrossOrigin]`; off unless an
     * origin is allowed). Answered here, before interceptors and
     * authentication (browsers send it without credentials). The policy is the
     * one of the route the preflight asks about
     * (Access-Control-Request-Method on the same path), else the global one.
     *
     * @return bool True when the request was a preflight and is complete.
     */
    private function answerPreflight(
        HttpRequest $request,
        ResponseEntity $response,
        string $uri,
        ?float $startTime,
        ?ApiVersioning $versioning = null,
        ?string $rawVersion = null,
        bool $versionedOnly = false
    ): bool {
        if (!CorsPolicy::isPreflight($request)) {
            return false;
        }
        $askedMethod = (string)$request->getFirstHeader(HttpHeaders::ACCESS_CONTROL_REQUEST_METHOD);
        $asked = null;
        $registry = $this->mappingRegistry;
        if ($versioning !== null && $registry instanceof VersionedRequestMappingRegistry
            && $registry->hasVersionedCandidate($uri, $askedMethod)) {
            // 2.4+: the #[CrossOrigin] of the variant the actual request would reach: the
            // preflight's own version (query or path), else the default version.
            $found = $registry->findVersioned($uri, $askedMethod,
                $this->quietVersion($request, $versioning, $rawVersion), $versionedOnly);
            $asked = $found->outcome === VersionedMatch::MATCH ? $found->match : null;
        }
        $asked ??= $this->mappingRegistry->find($uri, $askedMethod);
        $policy = $asked !== null ? $this->routeCorsPolicy($asked) : $this->corsPolicy;
        if ($policy === null) {
            return false;
        }

        $policy->handlePreflight($request, $response);
        if ($response->getStatus()->getValue() === 403 && ErrorCodeSettings::includeCode()) {
            // 2.4+: a refused preflight answers a coded error body in the
            // configured format (before 2.4, or with includeCode false: no body).
            $this->logRequestCompleted($request, $response, $startTime);
            $this->errorController->handleError($request, $response, HttpStatus::$FORBIDDEN,
                new HttpRestException(HttpStatus::$FORBIDDEN, 'CORS request not allowed')
                    ->withWinterErrorCode(WebError::CORS_REJECTED));
            return true;
        }
        /** @var ResponseRenderer $renderer */
        $renderer = $this->appCtx->beanByClass(ResponseRenderer::class);
        $renderer->render($response, $request);
        $this->logRequestCompleted($request, $response, $startTime);
        return true;
    }

    /**
     * The global CORS policy with the route's `#[CrossOrigin]` attributes
     * (class level, then method level) layered over it. Resolved once per route.
     */
    private function routeCorsPolicy(MatchedRequestMapping $route): ?CorsPolicy {
        $mapping = $route->getMapping();
        $id = $mapping->getId();
        if (!isset($this->routeCorsPolicies[$id])) {
            $owner = $mapping->getRefOwner();
            $attributes = [];
            if ($owner instanceof RefMethod) {
                foreach ($owner->getDeclaringClass()->getAttributes(CrossOrigin::class) as $attr) {
                    $attributes[] = $attr->newInstance();
                }
                foreach ($owner->getAttributes(CrossOrigin::class) as $attr) {
                    $attributes[] = $attr->newInstance();
                }
            }
            $this->routeCorsPolicies[$id] = CorsPolicy::resolve($this->corsPolicy, ...$attributes) ?? false;
        }
        return $this->routeCorsPolicies[$id] ?: null;
    }

    /**
     * Renders a failure response through the error controller and notifies
     * interceptors via afterCompletion(). On classic SAPIs the process ends
     * here; under Swoole control returns so the worker can serve the response.
     *
     * @param HttpRequest $request Failed request.
     * @param ResponseEntity $response Response to fill.
     * @param HttpStatus $status Status to render (e.g. 404, 500).
     * @param Throwable|null $t Failure cause, when known.
     */
    protected function handleError(
        HttpRequest $request,
        ResponseEntity $response,
        HttpStatus $status,
        ?Throwable $t = null,
        ?float $startTime = null
    ): void {
        // Trace first: on classic SAPIs the error render below exits the process.
        // A thrown 4xx is logged with its own status (the error controller
        // renders that one); $status passed on below stays unchanged.
        $this->logRequestCompleted($request, $response, $startTime, self::traceStatus($status, $t));

        // 2.4+: headers an exception carries (Allow, Accept-Post, Retry-After...),
        // set here so every error controller, custom ones included, sends them.
        if ($t instanceof ResponseHeadersSource) {
            self::applyResponseHeaders($response, $t);
        }

        $this->errorController->handleError($request, $response, $status, $t);

        try {
            $this->afterCompletion(
                $this->ctxData->getInterceptorRegistry(),
                $request,
                $response,
                $t
            );
        } catch (Throwable $e) {
            self::logException($e);
        }

        if ($request->exitsAfterResponse()) {
            System::exit();
        }
    }

    /**
     * The status the TRACE FINISH line logs for an error: a client-error
     * HttpRestException's own status, else the status passed to handleError().
     */
    public static function traceStatus(HttpStatus $status, ?Throwable $t): int {
        return ($t !== null && self::isExpectedRejection($t)) ? $t->getStatus()->getValue() : $status->getValue();
    }

    /**
     * Executes one matched endpoint in stages:
     *
     * 1. content-type check, path/query/body argument binding, injectable
     *    HttpRequest/ResponseEntity arguments;
     * 2. controller-level preHandle interceptors (a veto renders as-is);
     * 3. method-level AOP advice (begin/commit/failed, stopExecution);
     * 4. endpoint invocation, response merge, postHandle, render.
     *
     * A ResponseEntity returned (or supplied via stopExecution) is merged
     * into the response; any other value becomes the body. Endpoint
     * failures propagate to dispatch() after failed-advice runs.
     *
     * @param MatchedRequestMapping $route Matched route and URI variables.
     * @param HttpRequest $request Current request.
     * @param ResponseEntity $response Response to fill.
     * @throws
     */
    protected function routeRequest(
        MatchedRequestMapping $route,
        HttpRequest $request,
        ResponseEntity $response,
        ?float $startTime = null
    ): void {
        /** @var ResponseRenderer $renderer */
        $renderer = $this->appCtx->beanByClass(ResponseRenderer::class);
        /** @var PrometheusMetricRegistry $metrics */
        $metrics = $this->appCtx->beanByClass(PrometheusMetricRegistry::class);
        $interceptor = $this->ctxData->getInterceptorRegistry();
        $cors = $this->routeCorsPolicy($route);

        $timer = $metrics->startTimer('http_request_duration');
        try {
            if (!$this->preHandle($interceptor, $request, $response)) {
                try {
                    $this->afterCompletion($interceptor, $request, $response);
                } catch (Throwable $e) {
                    self::logException($e);
                }
                $cors?->applyToResponse($request, $response);
                $renderer->render($response, $request);
                return;
            }

            // 2.4+ #[RateLimited] on the endpoint: after preHandle() (auth has run, so the
            // principal key is known) and before the body is parsed.
            $this->rateLimits()?->checkRoute($route, $request, $response);

            $mapping = $route->getMapping();
            $method = $mapping->getRefOwner();
            if ($mapping->getBeanName() != '') {
                $controller = $this->appCtx->beanByName($mapping->getBeanName());
            } else if ($mapping->getBeanClass() != '') {
                $controller = $this->appCtx->beanByClass($mapping->getBeanClass());
            } else {
                $controller = $this->appCtx->beanByClass($method->getDeclaringClass()->getName());
            }
            $vars = $mapping->getRequestParams();
            $pathVars = $mapping->getAllowedPathVariables();
            $bodyMap = $mapping->getRequestBody();
            $injectableParams = $mapping->getInjectableParams();
            $consumes = $mapping->consumes;

            /**
             * STEP - 1 : Check Consuming Content Types
             */
            $contentType = $request->getContentType();
            if (!empty($consumes)) {
                $success = false;
                foreach ($consumes as $mediaType) {
                    if (self::isContentTypeSupported($contentType, $mediaType)) {
                        $success = true;
                        break;
                    }
                }

                if (!$success) {
                    // 2.4+: 415 with winter.web.strictStatusCodes (else 400 as before);
                    // the message repeats only a well-formed media type, never the raw header.
                    $strict = $this->isStrictStatusCodes();
                    $status = $strict ? HttpStatus::$UNSUPPORTED_MEDIA_TYPE : HttpStatus::$BAD_REQUEST;
                    $this->handleError(
                        $request,
                        $response,
                        $status,
                        new UnsupportedMediaTypeException(
                            $status,
                            $consumes,
                            $strict && strtoupper($request->getMethod()) === 'POST',
                            'Bad Request: expected request types ['
                                . implode(', ', $consumes)
                                . ', but got "' . self::mediaTypeForMessage($contentType) . '"'
                        ),
                        $startTime
                    );
                    return;
                }
            }

            /**
             * STEP - 2 : Check Requested Parameters
             */
            $args = [];
            $matches = $route->getMatching();
            foreach ($matches as $key => $value) {
                if (is_string($key) && isset($pathVars[$key])) {
                    /**
                     * STEP - 2.5 : Cast path variables to their declared type
                     */
                    try {
                        $args[$pathVars[$key]->getVariableName()] = self::castPathVariable(
                            (string)$value,
                            $pathVars[$key]->getVariableType(),
                            $pathVars[$key]->name
                        );
                    } catch (WinterException $e) {
                        $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, $e, $startTime);
                        return;
                    }
                }
            }

            /**
             * STEP - 3 : Validate Requested Parameters
             */
            foreach ($vars as $var) {
                try {
                    $args[$var->getVariableName()] = $this->getRequestParamValue($request, $var);
                } catch (WinterException $e) {
                    $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, $e, $startTime);
                    return;
                } catch (Throwable $e) {
                    self::logError(
                        'Invalid parameter in the request - with error '
                            . $e::class . ': ' . $e->getMessage() . ', file: ' . $e->getFile()
                            . ', line: ' . $e->getLine()
                    );
                    $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, null, $startTime);
                    return;
                }
            }

            /**
             * STEP - 4 : Map Request BODY to Object
             */
            if ($bodyMap) {

                try {
                    $args[$bodyMap->getVariableName()] = $this->parseBody($request, $bodyMap, $contentType);
                } catch (WinterException $e) {
                    $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, $e, $startTime);
                    return;
                } catch (Throwable $e) {
                    self::logError(
                        'Could not understand the request - with error '
                            . $e::class . ': ' . $e->getMessage() . ', file: ' . $e->getFile()
                            . ', line: ' . $e->getLine()
                    );
                    $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, null, $startTime);
                    return;
                }
            }

            /**
             * STEP - 4.5 : Validation, Phase A (built-in constraints only)
             *
             * Pure CPU, no bean access: rejects malformed input before
             * controller interceptors, authorization aspects, transactions
             * or locks. Same local 400 pattern as the binding stages above.
             */
            $validationGroups = $bodyMap?->validationGroups ?? [];
            $builtinConstraints = $mapping->getBuiltinConstraints();
            if ($builtinConstraints !== [] && $this->isValidationEnabled()) {
                $run = $this->validator()->validateParameters(
                    $builtinConstraints,
                    $args,
                    $validationGroups,
                    DefaultValidator::PHASE_BUILTIN
                );
                if ($run->hasViolations()) {
                    $this->recordViolations($metrics, $route, $request, DefaultValidator::PHASE_BUILTIN, $run->getViolations());
                    $this->handleError($request, $response, HttpStatus::$BAD_REQUEST, $run->exception(), $startTime);
                    return;
                }
            }

            /**
             * STEP - 5 : Prepare Injectable Method Arguments
             */
            $resolvers = $interceptor->getArgumentResolvers();
            foreach ($injectableParams as $injectableParam) {
                if (!$injectableParam->hasType()) {
                    continue;
                }
                /** @var ReflectionNamedType $type */
                $type = $injectableParam->getType();
                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }

                if ($type->getName() === HttpRequest::class) {
                    $args[$injectableParam->getName()] = $request;
                } else if ($type->getName() === ResponseEntity::class) {
                    $args[$injectableParam->getName()] = $response;
                } else if ($type->getName() === ApiVersion::class) {
                    // 2.4+: the request's API version; null on a version-neutral request without one.
                    $args[$injectableParam->getName()] = $request->getAttribute(self::ATTR_API_VERSION);
                } else if ($resolvers !== [] && !array_key_exists($injectableParam->getName(), $args)) {
                    // 2.4+ HandlerArgumentResolver; an HttpRestException it throws (401) is rendered with its status.
                    $resolver = InterceptorRegistry::resolverFor($resolvers, $type);
                    if ($resolver !== null) {
                        $args[$injectableParam->getName()] = $resolver->resolve($request, $response, $injectableParam->getDelegate());
                    }
                }
            }

            $missing = self::missingParameters($method, $args);
            if (!empty($missing)) {
                $this->handleError(
                    $request,
                    $response,
                    HttpStatus::$BAD_REQUEST,
                    new BadRequestBindingException(
                        BindingErrorKind::MissingParameter,
                        $missing[0],
                        'Bad Request: Missing parameter ' . $missing[0]
                    ),
                    $startTime
                );
                return;
            }

            /**
             * STEP - 6.1 : pre-intercept Controller
             */
            if ($controller instanceof ControllerInterceptor) {
                if (!$controller->preHandle($request, $response, $method->getDelegate())) {
                    $this->finishVetoed($interceptor, $renderer, $request, $response, $cors);
                    $this->logRequestCompleted($request, $response, $startTime);
                    return;
                }
            }

            /**
             * STEP - 6.2 : Execute Method (with AOP advice when present)
             *
             * Controller beans carry no proxy: the dispatcher invokes the
             * original reflected method, so method-level AOP attributes are
             * driven here instead — begin() before the body, commit()/failed()
             * around its outcome. stopExecution() skips the body and supplies
             * the response value directly.
             *
             * Intentional duplicate of NativeAopDriver::begin()/finish(): the
             * same protocol, kept inline on purpose. Controllers stay out of
             * native advice (ClassResourceScanner skips them) because the
             * extension verifies a stopExecution() value against the declared
             * return type, and existing endpoints rely on an aspect supplying
             * e.g. a ResponseEntity regardless of that type. Deliberate
             * differences: no return-type verification, no #[Async] enqueue
             * (rejected on controllers), and no "AOP invocation failed" log
             * (request errors are already logged by the dispatcher).
             * Any other protocol change must be made in both places.
             */
            $aopRegistry = $this->ctxData->getAopRegistry();
            $aopOwner = $method->getDeclaringClass()->getName();
            $aopName = $method->getShortName();
            $aopInterceptor = $aopRegistry->has($aopOwner, $aopName)
                ? $aopRegistry->get($aopOwner, $aopName)
                : null;
            $aopExCtx = $aopInterceptor !== null
                ? new AopExecutionContext($controller, self::positionalArguments($method, $args))
                : null;

            // Native path: winter_boot_advise() already intercepts this
            // method in the VM with the same protocol, so driving it here
            // as well would run every aspect twice. Controller methods are
            // never advised (they carry no proxy), hence the is_advised()
            // check instead of a blanket flag.
            $nativeDriven = $aopInterceptor !== null
                && NativeAopDriver::isNativeActive()
                && winter_boot_is_advised($aopOwner, $aopName);

            if ($aopInterceptor !== null && !$nativeDriven) {
                $aopInterceptor->aspectBegin($aopExCtx);
                $aopExCtx->setBeginDone();
            }

            if ($aopExCtx !== null && !$nativeDriven && $aopExCtx->isStopExecution()) {
                $out = $aopExCtx->getResult();
            } else {
                try {
                    /**
                     * Validation, Phase B (custom constraints): after
                     * ControllerInterceptor::preHandle() and AOP begin, so an
                     * authorization aspect runs first; a violation fails like
                     * the body's first statement (aspectFailed() rolls back).
                     */
                    $customConstraints = $mapping->getCustomConstraints();
                    if ($customConstraints !== [] && $this->isValidationEnabled()) {
                        $run = $this->validator()->validateParameters(
                            $customConstraints,
                            $args,
                            $validationGroups,
                            DefaultValidator::PHASE_CUSTOM
                        );
                        if ($run->hasViolations()) {
                            $this->recordViolations($metrics, $route, $request, DefaultValidator::PHASE_CUSTOM, $run->getViolations());
                            throw $run->exception();
                        }
                    }
                    $out = $method->invokeArgs($controller, $args);
                } catch (Throwable $e) {
                    if ($aopInterceptor !== null && !$nativeDriven) {
                        $aopExCtx->setException($e);
                        $aopExCtx->setFailed();
                        $aopInterceptor->aspectFailed($aopExCtx, $e);
                    }
                    throw $e;
                }
                if ($aopInterceptor !== null && !$nativeDriven) {
                    $aopExCtx->setSuccess();
                    $aopExCtx->setResult($out);
                    try {
                        $aopInterceptor->aspectCommit($aopExCtx, $out);
                        $aopExCtx->setSuccess();
                    } catch (Throwable $e) {
                        $aopExCtx->setException($e);
                        $aopExCtx->setCommitFailed();
                        if ($aopExCtx->getPropagatedCommitFailure() === $e) {
                            throw $e;
                        }
                        self::logException($e);
                    }
                }
            }

            if ($out instanceof ResponseEntity) {
                $response->merge($out);
            } else {
                $response->setBody($out);
            }

            $streamingBody = $response->getBody();
            if ($streamingBody instanceof StreamingBody) {
                $cors?->applyToResponse($request, $response);
                $this->reapplyVersionHeaders($request, $response);
                $this->sendStreamingResponse(
                    $streamingBody,
                    $interceptor,
                    $controller instanceof ControllerInterceptor ? $controller : null,
                    $method->getDelegate(),
                    $request,
                    $response,
                    $startTime
                );
                return;
            }


            /**
             * STEP - 6.3 : post-intercept Controller
             */
            $this->postHandle($interceptor, $request, $response);
            if ($controller instanceof ControllerInterceptor) {
                $controller->postHandle($request, $response, $method->getDelegate());
            }

            // A returned ResponseEntity was merged over the headers set at
            // arrival (Vary in particular); the CORS headers are idempotent.
            $cors?->applyToResponse($request, $response);
            $this->reapplyVersionHeaders($request, $response);
            $renderer->render($response, $request);

            try {
                $this->afterCompletion($interceptor, $request, $response);
            } catch (Throwable $e) {
                self::logException($e);
            }

            $this->logRequestCompleted($request, $response, $startTime);
        } finally {
            // Single observation point: stop() records on every call, so
            // the timer must stop exactly once, on all paths alike.
            // Route template, not the raw URI: path values would create an
            // unbounded number of metric series.
            $timer->stop(['path' => self::routeLabel($route), 'method' => $request->getMethod()]);
        }
    }

    /**
     * Sends a {@see StreamingBody} response, keeping the interceptor order
     * of every other response:
     *
     * 1. postHandle() (app-level, then the controller's), in the request's
     *    coroutine before the producer runs, so headers and cookies they set
     *    (a refreshed session cookie) go out with the first chunk. A failure
     *    here fails the request like any other.
     * 2. The producer, with a writer that sends the head with the first
     *    chunk and every write as one chunk.
     * 3. afterCompletion() once, after the stream ended.
     *
     * A producer failure before anything was written propagates, so the
     * request fails through the error controller like any other. Once the
     * head is out the failure can no longer change the status: it is logged,
     * the response ends and afterCompletion() receives it. Nothing from that
     * point reaches handleError(), which would write into the open stream.
     *
     * @throws Throwable postHandle() failure, or a producer failure before the first chunk
     */
    protected function sendStreamingResponse(
        StreamingBody $body,
        InterceptorRegistry $registry,
        ?ControllerInterceptor $controller,
        \ReflectionMethod $handler,
        HttpRequest $request,
        ResponseEntity $response,
        ?float $startTime
    ): void {
        $this->postHandle($registry, $request, $response);
        $controller?->postHandle($request, $response, $handler);

        $writer = new StreamedResponseWriter($response, $response->getOutputStream());
        $failure = null;
        try {
            $body->run($writer);
        } catch (Throwable $e) {
            if (!$writer->isCommitted()) {
                throw $e;
            }
            $failure = $e;
            self::logException($e, 'Streamed response failed after it started');
        }
        $writer->end();
        if ($failure === null && $writer->hasFailed()) {
            self::logDebug('Streamed response stopped: client disconnected after '
                . $writer->getBytesWritten() . ' bytes');
        }

        try {
            $this->afterCompletion($registry, $request, $response, $failure);
        } catch (Throwable $e) {
            self::logException($e);
        }
        $this->logRequestCompleted($request, $response, $startTime);
    }

    /**
     * ----
     * Parse Body and Map to object
     *
     * Decodes the raw body according to its content type (JSON, XML,
     * form-urlencoded, multipart, plain text) into the declared body
     * class. Undecodable or mistyped bodies fail the request as 400.
     *
     * @param HttpRequest $request Current request.
     * @param RequestBody $body Body mapping declared by the endpoint.
     * @param string $contentType Request content type.
     * @return object|string|null Mapped body.
     * @throws WinterException When the body cannot be understood.
     */
    protected function parseBody(
        HttpRequest $request,
        RequestBody $body,
        string $contentType
    ): object|string|null {


        $rawBody = $request->getRawBody();
        $varType = $body->getVariableType();
        if ($varType === 'string') {
            return $rawBody;
        }

        if (str_contains($contentType, MediaType::APPLICATION_FORM_URLENCODED)) {

            try {
                // WB-003: bind from the request, never process globals.
                return ObjectCreator::createObject($varType, $request->getPostParams());
            } catch (Throwable $e) {
                self::logBadInput($e);
                throw new BadRequestBindingException(BindingErrorKind::BodyBinding, null, 'Bad Request: Unexpected data passed');
            }
        } else if (str_contains($contentType, MediaType::MULTIPART_FORM_DATA)) {
            // WB-003: bind from the request, never process globals.
            $data = $request->getPostParams();
            $files = $request->getFiles();
            if (!empty($files)) {
                $data = array_merge($data, $files);
            }
            try {
                return ObjectCreator::createObject($varType, $data);
            } catch (Throwable $e) {
                self::logBadInput($e);
                throw new BadRequestBindingException(BindingErrorKind::BodyBinding, null, 'Bad Request: Unexpected data passed');
            }
        } else if (
            !$body->disableParsing
            && (empty($contentType) || str_contains($contentType, MediaType::APPLICATION_JSON))
        ) {
            // WB-009: never log raw bodies; they may carry credentials.
            try {
                $row = JsonUtil::decodeArray($rawBody);
            } catch (Throwable $e) {
                self::logBadInput($e);
                throw new BadRequestBindingException(
                    BindingErrorKind::BodyInvalidJson,
                    null,
                    'Bad Request: Invalid JSON, ' . $e->getMessage()
                );
            }

            try {
                return ObjectCreator::createObject($varType, $row);
            } catch (Throwable $e) {
                self::logBadInput($e);
                throw new BadRequestBindingException(
                    BindingErrorKind::BodyBinding,
                    null,
                    'Bad Request: Wrong JSON data passed, ' . $e->getMessage()
                );
            }
        } else if (!$body->disableParsing && (str_contains($contentType, MediaType::APPLICATION_XML)
            || str_contains($contentType, MediaType::TEXT_XML))) {
            // WB-009: never log raw bodies; they may carry credentials.
            try {
                return ObjectCreator::createObjectXml($varType, $rawBody);
            } catch (Throwable $e) {
                self::logBadInput($e);
                throw new BadRequestBindingException(BindingErrorKind::BodyBinding, null, 'Bad Request: Wrong XML data passed');
            }
        }

        try {
            return ObjectCreator::createObject($varType, $rawBody);
        } catch (Throwable $e) {
            self::logBadInput($e);
            throw new BadRequestBindingException(BindingErrorKind::BodyBinding, null, 'Bad Request: Unexpected data passed');
        }
    }

    /**
     * ---------
     * Find and Map the requested parameter to controller argument
     *
     * Reads one declared parameter from the request source it names
     * (query, post, cookie, header, or query-then-post by default),
     * enforces required/default rules, and casts it to the declared
     * variable type. Missing required or mistyped values fail as 400.
     *
     * @param HttpRequest $request Current request.
     * @param RequestParam $var Parameter declaration of the endpoint.
     * @return mixed Bound and cast value.
     * @throws WinterException On missing required or invalid values.
     */
    protected function getRequestParamValue(HttpRequest $request, RequestParam $var): mixed {
        $type = $var->getVariableType();

        $value = match ($var->getSource()) {
            'get' => $request->getQueryParam($var->name),
            'post' => $request->getPostParam($var->name),
            'cookie' => $request->getCookie($var->name),
            'header' => $type->hasType('array') ?
                $request->getHeader($var->name) : $request->getFirstHeader($var->name),
            default => $request->hasQueryParam($var->name) ?
                $request->getQueryParam($var->name) : $request->getPostParam($var->name),
        };

        if ($var->required && is_null($value)) {
            throw new BadRequestBindingException(
                BindingErrorKind::ParamMissing,
                $var->name,
                'Bad Request: ' . $var->getRequiredText()
            );
        }

        try {
            return $type->castValue(
                $value,
                0,
                $var->defaultValue
            );
        } catch (NullPointerException $ex) {
            self::logBadInput($ex, 'Parameter "' . $var->name . '": ');
            throw new BadRequestBindingException(
                BindingErrorKind::ParamMissing,
                $var->name,
                'Bad Request: ' . $var->getRequiredText()
            );
        } catch (Throwable $e) {
            self::logBadInput($e, 'Parameter "' . $var->name . '": ');
            throw new BadRequestBindingException(
                BindingErrorKind::ParamInvalid,
                $var->name,
                'Bad Request: ' . $var->getInvalidText()
            );
        }
    }


    /**
     * Casts a raw path-variable match to the declared type (STEP 2.5). The
     * route regex already fixed the shape (int digits, float d.d, bool
     * true|false), so this reproduces PHP's weak-mode coercion exactly
     * (leading zeros included: "007" is 7) except that `bool` "false" is
     * false and an int above PHP_INT_MAX is a 400 instead of a TypeError.
     *
     * @throws WinterException on int overflow (answered 400)
     */
    public static function castPathVariable(string $raw, string $type, string $name): int|float|bool|string {
        // The route regexes end in "$", which also admits one trailing "\n"
        // ("true\n" matches "^(true|false)$"); typed values drop it.
        if ($type !== 'string' && str_ends_with($raw, "\n")) {
            $raw = substr($raw, 0, -1);
        }
        switch ($type) {
            case 'int':
                $digits = ltrim($raw, '0');
                $max = (string)PHP_INT_MAX;
                if (strlen($digits) > strlen($max)
                    || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
                ) {
                    throw new BadRequestBindingException(
                        BindingErrorKind::ParamInvalid,
                        $name,
                        'Bad Request: Invalid value for path variable "' . self::sanitizeUriForError($name) . '"'
                    );
                }
                return (int)$raw;
            case 'float':
                return (float)$raw;
            case 'bool':
                return $raw === 'true';
            default:
                return $raw;
        }
    }

    /** `winter.web.validation.enabled` (default true): automatic HTTP validation. */
    protected function isValidationEnabled(): bool {
        return $this->ctxData->getPropertyContext()->getBool('winter.web.validation.enabled', true);
    }

    /**
     * The Validator bean, or a default one built from winter.web.validation.*
     * when the context has none (stateless, so caching it is safe).
     */
    protected function validator(): DefaultValidator {
        if ($this->validator === null) {
            $this->validator = $this->appCtx->hasBeanByClass(DefaultValidator::class)
                ? $this->appCtx->beanByClass(DefaultValidator::class)
                : DefaultValidator::fromProperties($this->appCtx, $this->ctxData->getPropertyContext());
        }
        return $this->validator;
    }

    /**
     * One DEBUG line (field paths and codes only, never values) and the
     * http_validation_failures counter (route template, method, phase, code).
     *
     * @param ConstraintViolation[] $violations
     */
    private function recordViolations(
        PrometheusMetricRegistry $metrics,
        MatchedRequestMapping $route,
        HttpRequest $request,
        string $phase,
        array $violations
    ): void {
        self::logDebug('Validation failed: ' . DefaultValidator::summarize($violations));
        $perCode = [];
        foreach ($violations as $v) {
            $perCode[$v->code] = ($perCode[$v->code] ?? 0) + 1;
        }
        try {
            foreach ($perCode as $code => $n) {
                $metrics->incrBy('http_validation_failures', $n, [
                    'path' => self::routeLabel($route),
                    'method' => $request->getMethod(),
                    'phase' => $phase,
                    'code' => $code,
                ]);
            }
        } catch (Throwable $e) {
            self::logDebug('Could not record validation metrics: ' . $e::class);
        }
    }

    /**
     * Compares media types exactly after stripping parameters (e.g.
     * "; charset=utf-8") and case. A substring match would wrongly accept
     * types like "application/json-malicious" for "application/json".
     */
    protected static function isContentTypeSupported(string $contentType, string $mediaType): bool {
        $actual = strtolower(trim((string)strtok($contentType, ';')));
        $expected = strtolower(trim((string)strtok($mediaType, ';')));
        return $actual !== '' && $actual === $expected;
    }

    /**
     * Logged as one INFO line without a stack trace, with its own status:
     * a client error, or a 2.4+ ResilienceRejection HttpRestException
     * (e.g. the 503 of a concurrency limit).
     */
    public static function isExpectedRejection(Throwable $t): bool {
        return self::isClientError($t) || ($t instanceof HttpRestException && $t instanceof ResilienceRejection);
    }

    /**
     * A failure the client caused and the error controller answers with
     * a 4xx: a HttpRestException carrying a status below 500.
     */
    public static function isClientError(Throwable $t): bool {
        if (!$t instanceof HttpRestException) {
            return false;
        }
        $code = $t->getStatus()->getValue();
        return $code >= 400 && $code < 500;
    }

    /**
     * Request input that could not be bound (query values, body) is the
     * client's mistake, answered with 400: DEBUG, one line, no stack trace.
     */
    protected static function logBadInput(Throwable $e, string $prefix = ''): void {
        // The parameter name comes from code; only the message describes the input.
        self::logDebug('Bad request input: ' . $prefix . $e::class . ': ' . $e->getMessage());
    }

    /**
     * The path routing matches, in one canonical form: query removed, the
     * context path stripped on a segment boundary, repeated slashes
     * collapsed, one leading "/". Percent-encoding is not decoded (routing
     * does not decode either). "//ctx//a//b/?x=1" with context path "ctx"
     * is "/a/b".
     */
    public static function routingPath(string $uri, string $contextPath): string {
        $path = (string)strtok($uri, '?');
        if (str_starts_with($uri, '?')) {
            $path = '';
        }
        $path = self::stripContextPath(trim($path, '/'), trim($contextPath, '/'));
        return '/' . trim((string)preg_replace('#/+#', '/', $path), '/');
    }

    /** The load shedder, or null when shedding is off (one check per request). */
    private function shedder(): ?LoadShedder {
        if ($this->shedder === false) {
            return null;
        }
        if ($this->shedder === null) {
            $s = LoadShedder::of($this->appCtx);
            $this->shedder = ($s !== null && $s->isActive()) ? $s : false;
        }
        return $this->shedder ?: null;
    }

    /** The rate limiters, or null when no limit is declared (one check per request). */
    private function rateLimits(): ?RateLimiterRegistry {
        if ($this->rateLimits === false) {
            return null;
        }
        if ($this->rateLimits === null) {
            $reg = RateLimiterRegistry::of($this->appCtx);
            $this->rateLimits = ($reg !== null && $reg->isActive()) ? $reg : false;
        }
        return $this->rateLimits ?: null;
    }

    /**
     * One INFO line for an expected rejection; no stack trace. The message
     * is app text and may carry request data, so it is not logged; a rate
     * limit names its limiter and key source, never the key.
     */
    private function logRejection(HttpRequest $request, string $uri, HttpRestException $t): void {
        $why = $t instanceof RateLimitExceededException
            ? 'rate limit \'' . $t->getLimiterName() . '\', key source ' . $t->getKeySource()
            : $t::class;
        self::logInfo('Request [' . $request->getMethod() . '] ' . self::sanitizeUriForError($uri)
            . ' answered ' . $t->getStatus()->getValue() . ' (' . $why . ')');
    }

    /**
     * The routing path of a request: the {@see ATTR_ROUTING_PATH} attribute
     * the dispatcher sets before any interceptor runs (a later path
     * strategy, such as API versioning, may have removed a segment from it),
     * else {@see routingPath()} of its URI with the given context path.
     */
    public static function routingPathOf(HttpRequest $request, string $contextPath = ''): string {
        $path = $request->getAttribute(self::ATTR_ROUTING_PATH);
        return is_string($path) ? $path : self::routingPath($request->getUri(), $contextPath);
    }

    /**
     * Removes the configured context path from a trimmed URI, only on a
     * segment boundary ("api" strips "api/users", not "apiary/x").
     */
    public static function stripContextPath(string $uri, string $contextPath): string {
        if ($contextPath === '') {
            return $uri;
        }
        if ($uri === $contextPath) {
            return '';
        }
        if (str_starts_with($uri, $contextPath . '/')) {
            return trim(substr($uri, strlen($contextPath)), '/');
        }
        return $uri;
    }

    /**
     * Required parameters with no bound argument. A bound null counts as
     * present (array_key_exists, not isset).
     *
     * @return string[]
     */
    public static function missingParameters(\ReflectionFunctionAbstract|RefMethod $method, array $args): array {
        $missing = [];
        foreach ($method->getParameters() as $param) {
            if (array_key_exists($param->getName(), $args) || $param->isOptional()) {
                continue;
            }
            $missing[] = $param->getName();
        }
        return $missing;
    }

    /**
     * Name-keyed endpoint arguments re-ordered by parameter position, the
     * shape every other AOP entry point hands to aspects (`#{param}`
     * templates and key generators read arguments by position). An omitted
     * optional parameter takes its declared default.
     *
     * @return array<int, mixed>
     */
    public static function positionalArguments(\ReflectionFunctionAbstract|RefMethod $method, array $args): array {
        $out = [];
        foreach ($method->getParameters() as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $args)) {
                $out[$param->getPosition()] = $args[$name];
            } else if ($param->isDefaultValueAvailable()) {
                $out[$param->getPosition()] = $param->getDefaultValue();
            }
        }
        return $out;
    }

    /**
     * Metric label for a matched route: its declared path template.
     */
    public static function routeLabel(MatchedRequestMapping $route): string {
        $paths = [];
        foreach ($route->getMapping()->getUriPaths() as $uriPath) {
            $paths[] = '/' . trim($uriPath->getRaw(), '/');
        }
        return implode('|', $paths);
    }

    /**
     * Whether an app-level interceptor pattern applies to a URI. Tested on
     * the raw URI and on the normalised form routing uses (repeated slashes
     * collapsed), so "//admin/x" cannot reach an "admin/x" route while
     * skipping an "^/admin" interceptor.
     */
    public static function interceptorMatches(string $regexPath, string $uri): bool {
        $pattern = '/' . $regexPath . '/';
        if (preg_match($pattern, $uri)) {
            return true;
        }
        $normalised = '/' . trim((string)preg_replace('#/+#', '/', $uri), '/');
        return $normalised !== $uri && preg_match($pattern, $normalised) === 1;
    }

    /**
     * Completes a request vetoed by a ControllerInterceptor: renders the
     * response as-is and still runs afterCompletion() hooks.
     */
    protected function finishVetoed(
        InterceptorRegistry $registry,
        ResponseRenderer $renderer,
        HttpRequest $request,
        ResponseEntity $response,
        ?CorsPolicy $cors = null
    ): void {
        $cors?->applyToResponse($request, $response);
        $renderer->render($response, $request);
        try {
            $this->afterCompletion($registry, $request, $response);
        } catch (Throwable $e) {
            self::logException($e);
        }
    }

    /**
     * Strips control characters and truncates a request URI before it is
     * echoed into 404 messages and logs, blocking log injection and
     * reflected content via the error body.
     */
    public static function sanitizeUriForError(string $uri): string {
        $uri = (string)preg_replace('/[\x00-\x1F\x7F]+/', '', $uri);
        return strlen($uri) > 512 ? substr($uri, 0, 512) : $uri;
    }

    /**
     * Whether request tracing is enabled via
     * `winter.web.request.enableTrace: true` in application.yml.
     */
    protected function isTraceEnabled(): bool {
        return $this->ctxData->getPropertyContext()->getBool('winter.web.request.enableTrace', false);
    }

    /** `winter.web.strictStatusCodes` (2.4+, default false): 405 + Allow and 415. */
    protected function isStrictStatusCodes(): bool {
        return $this->ctxData->getPropertyContext()->getBool('winter.web.strictStatusCodes', false);
    }

    /**
     * Methods mapped for a path no route matched for the request method.
     * Only registries offering allowedMethods() (not part of the
     * RequestMappingRegistry interface) take part.
     *
     * @return string[]
     */
    protected function allowedMethodsFor(string $uri, ?ApiVersion $version = null): array {
        if (!method_exists($this->mappingRegistry, 'allowedMethods')) {
            return [];
        }
        try {
            return (array)($this->mappingRegistry instanceof VersionedRequestMappingRegistry
                ? $this->mappingRegistry->allowedMethods($uri, $version)
                : $this->mappingRegistry->allowedMethods($uri));
        } catch (Throwable $e) {
            self::logException($e);
            return [];
        }
    }

    /**
     * Sets the headers an exception carries. A header that is refused
     * (CR/LF in the value) is skipped with a WARNING naming the header
     * only, never its value; this never throws from the error path.
     */
    public static function applyResponseHeaders(ResponseEntity $response, ResponseHeadersSource $source): void {
        try {
            $headers = $source->getResponseHeaders();
        } catch (Throwable $e) {
            self::logWarning('Could not read error response headers (' . $e::class . ')');
            return;
        }
        foreach ($headers as $name => $value) {
            try {
                $response->getHeaders()->set((string)$name, (string)$value);
            } catch (Throwable) {
                self::logWarning('Skipped invalid error response header "'
                    . self::sanitizeUriForError(substr((string)$name, 0, 64)) . '"');
            }
        }
    }

    /**
     * The request Content-Type as quoted in the consumes error: the media
     * type without parameters, trimmed and lowercased, if well formed;
     * "unsupported" otherwise; "" when there is none. Never the raw header.
     */
    public static function mediaTypeForMessage(string $contentType): string {
        if (trim($contentType) === '') {
            return '';
        }
        $type = strtolower(trim((string)strtok($contentType, ';')));
        return preg_match('~^[a-z0-9!#$&^_.+-]{1,64}/[a-z0-9!#$&^_.+-]{1,64}$~D', $type) ? $type : 'unsupported';
    }

    /**
     * Logs the arrival line instantly when a request reaches the dispatcher:
     * HTTP method plus endpoint URI. No status or duration exists yet — the
     * START marker tells it apart from the completion line. Only safe
     * metadata is logged — never headers, bodies or query values.
     *
     * @param HttpRequest $request Incoming request.
     */
    protected function logRequestReceived(HttpRequest $request): void {
        if (!$this->isTraceEnabled()) {
            return;
        }

        // WB-2.1-04: the URI is attacker-controlled; never log it raw.
        self::logInfo(sprintf(
            'TRACE START %s %s',
            $request->getMethod(),
            self::sanitizeUriForError($request->getUri())
        ));
    }

    /**
     * Logs the completion line once the exchange finished (success or
     * failure): endpoint URI, HTTP method, response status and time taken.
     * The FINISH marker plus status/duration tell it apart from the arrival
     * line. Only safe metadata is logged — never headers, bodies or query
     * values.
     *
     * @param HttpRequest $request Finished request.
     * @param ResponseEntity $response Finished response.
     * @param float|null $startTime microtime(true) captured at dispatch entry.
     * @param int|null $statusCode Explicit status (error paths set it on the
     *     response only during rendering, so callers pass it directly).
     */
    protected function logRequestCompleted(
        HttpRequest $request,
        ResponseEntity $response,
        ?float $startTime,
        ?int $statusCode = null
    ): void {
        if (!$this->isTraceEnabled()) {
            return;
        }

        $status = $statusCode ?? $response->getStatus()->getValue();
        $durationMs = $startTime !== null ? (microtime(true) - $startTime) * 1000 : 0.0;
        // WB-2.1-04: the URI is attacker-controlled; never log it raw.
        $uri = self::sanitizeUriForError($request->getUri());
        self::logInfo(sprintf(
            'TRACE FINISH %s %s -> %d (%.1f ms)',
            $request->getMethod(),
            $uri,
            $status,
            $durationMs
        ));
    }

    /**
     * Interceptor execution
     *
     * Runs preHandle() of every app-level interceptor whose path pattern
     * matches the request URI. The first veto (false) stops the chain and
     * the endpoint never runs.
     *
     * @param InterceptorRegistry $registry Matching interceptors by URI pattern.
     * @param HttpRequest $request Current request.
     * @param ResponseEntity $entity Response under construction.
     * @return bool False when an interceptor vetoed the request.
     */
    protected function preHandle(
        InterceptorRegistry $registry,
        HttpRequest $request,
        ResponseEntity $entity
    ): bool {
        $uri = $request->getUri();
        foreach ($registry->getInterceptors() as $regexPath => $interceptors) {
            if (!self::interceptorMatches($regexPath, $uri)) {
                continue;
            }
            foreach ($interceptors as $interceptor) {
                if (!$interceptor->preHandle($request, $entity)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Runs postHandle() of every URI-matching app-level interceptor after
     * the endpoint produced its response but before rendering.
     *
     * @param InterceptorRegistry $registry Matching interceptors by URI pattern.
     * @param HttpRequest $request Current request.
     * @param ResponseEntity $entity Response under construction.
     */
    protected function postHandle(
        InterceptorRegistry $registry,
        HttpRequest $request,
        ResponseEntity $entity
    ): void {
        $uri = $request->getUri();
        foreach ($registry->getInterceptors() as $regexPath => $interceptors) {

            if (!self::interceptorMatches($regexPath, $uri)) {
                continue;
            }
            foreach ($interceptors as $interceptor) {
                $interceptor->postHandle($request, $entity);
            }
        }
    }

    /**
     * Runs afterCompletion() of every URI-matching app-level interceptor
     * once the exchange is done — after render on success, or as part of
     * error handling on failure. Individual interceptor failures are
     * contained by the caller.
     *
     * @param InterceptorRegistry $registry Matching interceptors by URI pattern.
     * @param HttpRequest $request Finished request.
     * @param ResponseEntity $entity Finished response.
     * @param Throwable|null $ex Failure cause, when the exchange failed.
     */
    protected function afterCompletion(
        InterceptorRegistry $registry,
        HttpRequest $request,
        ResponseEntity $entity,
        ?Throwable $ex = null
    ): void {
        $uri = $request->getUri();
        foreach ($registry->getInterceptors() as $regexPath => $interceptors) {

            if (!self::interceptorMatches($regexPath, $uri)) {
                continue;
            }
            foreach ($interceptors as $interceptor) {
                $interceptor->afterCompletion($request, $entity, $ex);
            }
        }
    }
}
