# Changelog

## 2.4.4

### Changed
- The runtime Docker images build Swoole 6.3.2 instead of 6.3.1, bringing its HTTP/1, HTTP/2, WebSocket, coroutine and `Swoole\Table` iteration fixes; HTTP request methods are now treated as case-sensitive by Swoole.

## 2.4.3

### Security
- The runtime Docker images are rebuilt on PHP 8.5.14 (`php:8.5-cli-alpine`), which fixes CVE-2026-128988 (GHSA-8w5p-3fr7-83xp: `escapeshellarg()`/`escapeshellcmd()` bypass with legacy charsets, used by the SQL migrator's CLI executor). Apps and the sqlmigrator PHAR run outside the images need PHP 8.5.14 or later on the host.

## 2.4.2

### Changed
- The runtime Docker image builds Swoole 6.3.1 instead of 6.2.5, bringing its HTTP/1, HTTP/2, WebSocket and hooked-TLS security fixes; response header lookups were already case-insensitive, so 6.3's lowercased client header names change nothing.
- The `-hookall` images also build Swoole with `--enable-swoole-sqlite`, so PDO-sqlite queries yield to other coroutines under `SWOOLE_HOOK_ALL` instead of blocking the worker.

## 2.4.1

### Fixed
- Advised generator methods (`yield`) run their aspects once, when called, instead of again on every resume with a garbage result, which could crash the worker.

### Changed
- `guzzlehttp/promises` is required as `^3.2` instead of the `3.0.x-dev` branch, so the framework installs alongside guzzle 8.6.4+, the releases without the open guzzle security advisories.
- `ObjectCreator` binds request bodies and DB rows to objects from a per-class plan cached once per worker (properties, `#[JsonProperty]`, types), about 3× faster per object with the same results and errors.

## 2.4.0

### Fixed
- `#[CrossOrigin]` on a controller class or method no longer stops startup with "Call to undefined method CrossOrigin::init()" (broken since 2.1.8): the scanner calls `init()` only on attributes that have one.
- A CORS preflight on a versioned path uses the `#[CrossOrigin]` of its own version's endpoint (query or path strategy), else of the default version, instead of the first-registered version.
- A `ProblemDetailErrorController` subclass with its own constructor no longer crashes on every error render.
- Generated `#[HttpExchange]` proxies copy string defaults containing a newline exactly (a newline became a space).
- `#[PathVariable] bool` parameters receive `false` for `/false` (they received `true`), and an `int` path variable above `PHP_INT_MAX` answers 400 instead of 500: path variables are now cast to their declared type before the call.
- With `winter.web.request.enableTrace`, a 4xx `HttpRestException` thrown by an endpoint logs its real status in the `TRACE FINISH` line (it logged 500).
- `ErrorResponseException::httpStatus()` no longer emits a PHP warning for a status code `HttpStatus` does not list (e.g. 499); new `HttpStatus::findStatus()`.
- An enum carrying a stereotype attribute in a scanned namespace no longer fails startup with "cannot be Instantiable"; enums are never registered as beans.
- A custom `#[StereoTyped]` attribute whose constructor needs an argument (for example `#[Tag(string $name)]`) no longer fails startup with "without default value, so cannot instantiate this class"; attribute definitions are never registered as beans.
- The `scheduledtasks` actuator endpoint returned `{}` for every application; it now lists all scheduled tasks with their next and last runs.
- A restarted scheduler process resets the in-progress flag of its tasks, so a task interrupted by a crash runs again.
- `#[Scheduled]` validation messages show the attribute name instead of a literal `' . $stereoName . '`, and `fixedRateString` combined with `fixedDelayString` is detected correctly.
- An invalid `HandlerInterceptor` path pattern is reported with the pattern itself; the message showed a literal `$regexPath`.

### Added
- `winter.ai`: `ChatClient` and `ChatModel` for Claude (Anthropic Messages API) and OpenAI-compatible servers (OpenAI, Ollama, vLLM, Gemini), always streamed through `exchangeStream()`, with a tool loop over `#[McpTool]` methods (same pipeline and interceptors as `/mcp`, as the current caller) and `CallableToolCallback` closures, `streamTo()` events, iteration and token limits, retries before the first byte only, `WINTER-AI-*` codes and `FakeChatModel` for tests. Tools of a turn that no further model call may read (`maxIterations` or `maxRunTokens` reached) never run, and `options()` is checked like the single setters.
- `McpToolExecutor`: the `/mcp` tool-call pipeline (validation, interceptors, invoker, shaping, metrics) as a bean for other callers; `/mcp` behaves as before.
- `winter.i18n`: error and validation messages translated from YAML bundles (`messages_<locale>.yml`) for the locale chosen from `Accept-Language` or a `localeResolver` bean, with `LocaleContext`, `MessageSource`, `Content-Language` and `Vary`; off by default, and texts without a translation are unchanged.
- MCP errors carry their error code: JSON-RPC errors in `data.winterCode` and tool errors in `_meta.winterCode`; new codes `WINTER-MCP-0011`, `-0012` and `-0500`.
- `WinterTestApplication::boot()` for tests: one context per process with modules begun and no server, `#[TestBean]` and `boot(beans:)` test doubles applied before any bean is built (refused outside a test boot with `WINTER-TEST-0008`), `boot(properties:)`, and `ResettableTestBean`.
- `bin/winter-http-proxies.php` pre-generates the HTTP client proxies headless for `proxyMode: pregenerated` images, whose proxy directory may now belong to root; `WinterHeadlessWebApplication` takes property overrides.
- `WinterHeadlessWebApplication` and `HeadlessSafeModule`: build the full context for tools without beginning modules, eager beans, rate-limit stores, client groups or a server.
- Declarative HTTP clients: `#[HttpExchange]` interfaces with `#[GetExchange]`/`#[PostExchange]`/`#[PutExchange]`/`#[PatchExchange]`/`#[DeleteExchange]`/`#[HeadExchange]`/`#[StreamExchange]` methods become beans backed by generated classes, with client groups under `winter.http.clients.groups` (base URL, timeouts, static auth, header propagation, interceptors, error mapper), `#[Retryable]` on 408/429/502/503/504 with `Retry-After`, the `HTTPCL` error codes, and a test kit (`RecordingTransport`, `HttpExchangeTestFactory`).
- `#[RequestHeader]` and `#[CookieValue]` parameter attributes for HTTP client methods, and `JsonValueCodec`, the JSON encoder shared by MCP results and HTTP client bodies.
- `RestTemplate::addRequestCustomizer()` with `RestRequestCustomizer`/`RestRequestSpec`: per-call hooks that may change headers, path and query of every `exchange()` and `exchangeStream()` call (a changed scheme, host or port is refused with `WINTER-REST-0009`); `getRequestCustomizers()`, `getTransport()`, and `clone` copies the customizer list.
- `OrderedAopStereoType::getOrder()` orders the aspects of one method (lower begins first, equal orders keep declaration order); every existing AOP attribute stays at order 0, so existing apps run their aspects in the same order as before.
- Declarative validation: `#[NotNull]`, `#[NotBlank]`, `#[NotEmpty]`, `#[Length]`, `#[Size]`, `#[Range]`, `#[Email]`, `#[Pattern]` and `#[Valid]` (`dev\winterframework\validation\constraints`) on request DTO properties, `#[RequestParam]` and `#[PathVariable]` parameters; built-in constraints are checked after binding and before controller interceptors, custom constraints after AOP begin (so after authorization aspects); violations answer 400 with an `errors` list (`field`, `in`, `code`, `message`, never the rejected value).
- Custom constraints (`dev\winterframework\validation\Constraint`, `AbstractConstraint`) with access to beans through `ConstraintContext`, validation groups (`#[RequestBody(validationGroups: [...])]`), and an autowirable `Validator` bean.
- `#[Validated]` validates service and component method arguments through AOP (order -100, before `#[Transactional]` and `#[Lockable]`): a violation throws `MethodConstraintViolationException` (500 without detail when it reaches a controller), or `ConstraintViolationException` (400 with the field list) with `#[Validated(clientError: true)]`.
- `winter.web.validation.*` settings: `enabled`, `maxErrors`, `maxDepth`, `maxElements`.
- MCP service tools report `#[Validated]` violations of the tool's own arguments as a tool error listing the fields.
- Prometheus counter `http_validation_failures` (labels `path` route template, `method`, `phase`, `code`) and a boot INFO line counting validated request DTOs and route parameters.
- RFC 9457 problem details: `winter.web.problemdetails.enabled: true` renders framework errors (404, binding and validation 400s, `HttpRestException`, 500) as `application/problem+json` with `type`, `title`, `status`, `detail`, `instance` and extension members; `typeBaseUri` names the framework problem types, otherwise they are `about:blank`; `includeInstance` and `includeTimestamp` select optional members. Off by default.
- `ProblemDetail`, `ErrorResponse`, `ResponseHeadersSource`, `ErrorResponseException` (its headers are sent in both error formats) and an optional `problemDetailCustomizer` bean (`dev\winterframework\web\problem`), `ProblemDetailErrorController` (override `buildProblem()` in a subclass), and `ResponseEntity::problem()` for interceptors and controllers.
- `winter.web.strictStatusCodes: true` answers 405 with an `Allow` header when the path exists for other methods, and 415 (with `Accept-Post` for POST) for a `consumes` mismatch or a missing `Content-Type` (default off: 404 and 400 as before).
- Prometheus counter `http_error_responses` (labels `status` and `type`: framework slug, `about:blank` or `custom`) for problem-details responses.
- `#[Retryable]` (`dev\winterframework\resilience\stereotype`, order -500) retries a bean method with exponential backoff, jitter, `retryOn`/`noRetryOn`, a total time budget and named policies (`winter.resilience.retry.*`); each attempt re-runs the inner aspects (transactions, locks, caching, validation), backoff yields only the waiting coroutine, and the last exception propagates unchanged.
- Failures that are never retried, whatever `retryOn` says: `\Error`, `CancelledException`, 4xx `HttpRestException`s, remote 4xx except 408/429, remote 5xx except 502/503/504, validation, security and resilience rejections (`FailureClassifier`); a remote `Retry-After` is honoured up to `maxBackoffMs`.
- `#[Retryable(fallbackMethod: 'name')]` names a method of the same class or a parent (the exception first, then optionally the original arguments, with omitted ones at their defaults) that runs when the retries end; it runs only for exceptions of its first parameter's type, and a missing, private, static or unfit method fails startup (`WINTER-RETRY-0006`).
- `RetryTemplate` (injectable), `RetryPolicy`, `BackOff` and `RetryListener` (bean listeners are discovered) for programmatic retries; `winter.resilience.retry.enabled: false` turns every retry off.
- `#[ConcurrencyLimit(limit, limitString, waitMs, name)]` (order -200): at most `limit` concurrent executions per worker process on a `Swoole\Coroutine\Channel`, re-entrant per coroutine, failing fast by default with `ConcurrencyLimitExceededException` (503, generic message, `Retry-After: 1`); `winter.resilience.concurrencyLimit.limits.<name>` overrides a limit.
- Around aspects for custom AOP (`AroundAspect`, `AopInvocation::proceed()`, natively advised methods only); `AopContext` carries its aspect index and interceptor.
- Prometheus metrics `resilience_retry_calls{name,outcome}`, `resilience_retry_attempts{name}`, `resilience_concurrency_rejected{name}` and gauge `resilience_concurrency_in_use{name}`; retry names are capped at 256 per worker (`other` beyond).
- `AbstractPlatformTransactionManager::isTransactionActive()`, side-effect free.
- Stable error codes `WINTER-<AREA>-<NNNN>` (`dev\winterframework\exception\code`): codes are backed enums implementing `ErrorCode`, every framework exception implements `CodedException` (`getWinterErrorCode()`, `getWinterMessageArgs()`, `withWinterErrorCode()`), and `ErrorCodes::of()` resolves any throwable (`WINTER-CORE-0001` for foreign ones). Validation, problem-details, retry and concurrency-limit errors carry specific codes (`VALID`, `WEB`, `RETRY`, `AOP` areas); response bodies and log lines do not carry codes yet.
- Application error codes: an `ErrorCode` enum marked `#[ErrorCodes]` is registered at startup in the `ErrorCodeCatalog` bean (modules register theirs in `init()`), and a malformed, duplicate or framework-prefixed code fails startup; the catalog is frozen before the server starts.
- Coded subclasses of PHP built-ins (`WinterTypeError`, `WinterInvalidArgumentException`, `WinterLogicException`, … in `dev\winterframework\exception\builtin`); existing `catch` blocks of the built-in keep matching.
- `ErrorCodeAssert` (`dev\winterframework\test\error`) checks error-code enums and scans throw sites against a baseline, for core and module test suites.
- `#[Scheduled(cron: ...)]`: 5-field (minute first) or 6-field (second first) cron expressions with ranges, steps, lists, month/day names, `?`, `L` (last day of month) and `@yearly`/`@monthly`/`@weekly`/`@daily`/`@hourly` macros; `${...}` placeholders; `"-"` disables the task.
- `#[Scheduled(zone: ...)]` and `winter.task.scheduling.zone`: cron schedules in any IANA time zone with defined DST behaviour (a time skipped by spring-forward runs right after the change; repeated hours run fixed-time jobs once and hourly-wildcard jobs on both passes).
- `missedRun` (`MissedRun::SKIP` default or `RUN_ONCE`) with `misfireGraceSeconds` for fires that start too late.
- `#[Scheduled(onePodOnly: true)]` runs each fire on one pod of the cluster through a distributed `LockManager` (`lockManager`, `lockAtMostFor`, `lockAtLeastFor` with a safe automatic default, lease heartbeat, `winter.task.scheduling.lock.*`); fixed-rate tasks use an epoch-aligned grid so pods share fires; a lock store that cannot be reached skips the run.
- `CronExpression` (`dev\winterframework\task\scheduling\cron`) for parsing and computing next fire times in code.
- Error codes for scheduling (area `CRON`, `CronError`): `InvalidCronExpressionException` (`WINTER-CRON-0001`) and every cron, zone, `onePodOnly` and queue-capacity startup error carry a specific code.
- Scheduler run statistics (last run, duration, outcome, counts) and Prometheus metrics `scheduled_task_runs`, `scheduled_task_duration_seconds`, `scheduled_task_lateness_seconds`, `scheduled_task_lock_lost`.
- `winter.task.scheduling.shutdownGraceSeconds` (default: the server's `max_wait_time` minus 1): on SIGTERM or SIGINT the scheduler process stops starting tasks and waits for running ones, which before were killed at once; `WinterServer::shutdown()` waits for it up to the grace plus 1 s instead of 500 ms.
- User processes can opt in to the same graceful stop (`ServerWorkerProcess::installGracefulStop()`, `isStopRequested()`, `onStopRequested()`, `finishGracefulStop()`).
- A single core clock `dev\winterframework\util\Clock` with `SystemClock`, and `dev\winterframework\test\FakeClock` for tests.
- Request attributes `winter.web.route` (the matched route), `winter.web.routingPath` (context path and query removed, slashes collapsed) and, on WebSocket handshakes, `winter.web.websocket.path`, set before any interceptor runs; `DispatcherServlet::routingPath()` and `routingPathOf()` compute the routing path.
- `HandlerArgumentResolver` (`dev\winterframework\core\web`) with `InterceptorRegistry::addArgumentResolver()`: supplies unannotated, class-typed endpoint parameters (an `HttpRestException` it throws is answered with its status); MCP service tools leave such parameters out of their arguments and inject them per call.
- `RequiresBeanStereoType` and `RequiresModuleStereoType`: a marked attribute on a non-bean class, on an unmapped controller method, or from a module that is not enabled fails startup instead of being ignored; `winter.stereotypes.allowInert` relaxes the module check in a `dev` or `test` profile.
- `WebSocketOriginPolicy::sameHost()` is public.
- `#[RateLimited]` (order -300, repeatable) limits calls per client address, header, user (`PrincipalKeySource`), method argument or custom `RateLimitKeyResolver` with a sliding window; on endpoints it runs after `preHandle()` and before the body is bound and answers 429 with `Retry-After`, `RateLimit` and `RateLimit-Policy`; on services it throws `RateLimitExceededException`; on a controller method that is not a route it stops startup, since such methods are never intercepted.
- Rate-limit stores are chosen explicitly with `winter.resilience.ratelimit.store` (no default; startup stops without one): `local` counts per pod in a `Swoole\Table` shared by its workers, with a bounded overflow bucket and a sweeper; `onStoreFailure` (`local`, `allow`, `deny`) decides while a cluster store is unreachable.
- `winter.resilience.ratelimit.global` limits every request before routing (actuator routes exempt), and `RateLimiterRegistry::register()` declares limits from module code at startup.
- The `redis` rate-limit store (winter-data-redis 2.4) counts per cluster; startup logs a WARN when a cluster store is used without `SWOOLE_HOOK_TCP` in `server.swoole.hook_flags`, and `KeySource::PRINCIPAL` works out of the box with winter-security.
- `#[CircuitBreaker]` (order -400) stops calling a failing dependency: CLOSED, OPEN (503 `CallNotPermittedException` with `Retry-After`, or the `fallbackMethod`) and HALF_OPEN trials, opened by failure or slow-call rates over a sliding window, or the `ADAPTIVE` mode; client errors and other protections' refusals are not counted, and while a `#[Retryable]` on the method is retrying it, a failure goes back to the retry instead of the fallback.
- `winter.resilience.circuitbreaker.*` (`store: local` required, per pod; `maxBreakers`; `instances.<name>.*`), `CircuitBreakerRegistry::get()` for code, and a read-only `management.endpoint.circuitbreakers` actuator endpoint.
- Adaptive load shedding (`winter.resilience.shedding.*`, off by default, needs `server.swoole.hook_flags`): a worker answers 503 with `Retry-After: 1` (`WINTER-RATE-0004`) before routing when the pod's cgroup CPU is above `cpuThreshold` and its in-flight requests exceed its BBR estimate; actuator routes, `exclude` paths and MCP inner calls are never shed, plus metric `load_shed_requests`.
- `winter.web.trustedProxies` and `ClientIpResolver`: `X-Forwarded-For` gives the client address only when the connection comes from a listed proxy; IPv6 clients are counted per `/64`. A padded header is read from its last 1 KB and 20 entries, so it cannot make a client count as its proxy.
- Error codes for rate limits (area `RATE`, `RateError`): `WINTER-RATE-0001` on 429s, client-visible `WINTER-RATE-0002` when a `deny` store is down, and specific codes on every rate-limit startup error.
- Prometheus metrics `ratelimit_requests{limiter,outcome}` and `ratelimit_store_fallback{limiter,policy}`.
- API versioning: `winter.web.apiVersion.use` reads the version from a header, a query parameter or a `v`-prefixed path segment; `version: '1.2'` (fixed) or `'1.2+'` (baseline) on `#[RequestMapping]` and the `#[GetMapping]`/`#[PostMapping]`/`#[PutMapping]`/`#[PatchMapping]`/`#[DeleteMapping]` shortcuts selects the endpoint, and mappings without a version serve every version.
- Supported, detected and default API versions (`supportedVersions`, `detectSupportedVersions`, `defaultVersion`); on paths with versioned endpoints, malformed, unsupported, missing or unavailable versions answer 400 (`WINTER-APIVER-0001`–`0004`, problem types `api-version-*`) without echoing the value, and paths without versioned endpoints ignore the version.
- The path strategy removes the version segment only when the rest of the path has a versioned endpoint and the unchanged path matches nothing, so no existing route gets a new URL; `winter.web.routingPath` holds the path without it.
- `Deprecation`, `Sunset` and `Link` headers (RFC 9745, RFC 8594) for versions in `winter.web.apiVersion.deprecations`, `Vary` for the header strategy, and the deprecation headers added to the CORS exposed headers.
- The request's API version as an injectable `ApiVersion` handler parameter (non-nullable only on versioned endpoints, else startup stops with `WINTER-APIVER-0005`) and the `winter.apiVersion` request attribute; MCP tools on versioned endpoints run their own endpoint; actuator `mappings` lists each route's `version`.
- `RestTemplate` API versions: `ApiVersionInserter` (header, query or path) as a request customizer, `setDefaultApiVersion()`, `withApiVersion()` per call, `winter.rest.api-version.*` for the default bean and `apiVersion.*` on HTTP client groups (no longer refused at startup).
- Shared JSON Schema package `dev\winterframework\schema` (`SchemaDeriver` with `SchemaMode` INPUT, OUTPUT, REST_BODY and TYPED_BODY, a configurable `$ref` prefix and root inlining, `PhpDocTypeParser`, `SchemaValidator`, `SchemaConstraintContributor`, `SchemaException` coded `WINTER-OPENAPI-0001`), used by MCP and OpenAPI.
- OpenAPI 3.1 documents generated from the route registry at `<context-path>/openapi.json` and `.yaml` (`winter.openapi.*`, off by default): parameters, request bodies with validation constraints as schema keywords, response schemas from return types, `@return` PHPDoc and `#[ApiResponse]` (PHP property names, as `json_encode()` renders them), unique operation ids, tags, default error responses that match the legacy or problem-details body, `x-mcp-tool` links, `ETag`/304 and a deterministic order. Built once before serving (in the Swoole master).
- OpenAPI attributes `#[Operation]`, `#[ApiResponse]`, `#[Tag]`, `#[SecurityRequirement]`, `#[Schema]`, `#[Param]` and extension beans `SecuritySchemeProvider`, `OperationCustomizer`, `OpenApiCustomizer` and `ErrorResponseSchemaProvider`.
- With API versioning on, one OpenAPI document per supported version (`<path>/v<version>.json`): the endpoint the router picks for each version, the version as a header or query parameter or a `/vN/` path segment, and deprecation from `winter.web.apiVersion.deprecations`.
- `vendor/bin/winter-openapi.php` exports the OpenAPI document with a headless boot (no server, no module `begin()`, no connections); `--check` fails CI when the committed document is out of date.
- OpenAPI error codes `WINTER-OPENAPI-0001`–`0010` (area `OPENAPI`) on schema, configuration, boot and export errors.
- A class whose only class-level stereotype is the OpenAPI `#[Schema]` is never registered as a bean, so a DTO with constructor arguments may carry it in a scanned namespace.
- Application events: `ApplicationEventPublisher::publish()` and `#[EventListener]` methods matched by parameter type (class or interface), run in order inside `publish()`.
- Transactional outbox: `#[EventListener(durable: true)]` gets a row written in the publisher's transaction (`winter.events.outbox.*`, off by default), delivered at least once by `relay-N` processes with backoff, `FAILED` after `maxAttempts`, claims safe across pods, retention cleanup and graceful stop; events are stored as JSON and rebuilt from declared types, never `unserialize()`d. Error codes `WINTER-EVENT-0001`–`0008`.

### Security
- A URI variable of exactly `.` or `..` is refused (`WINTER-REST-0010`) in `RestTemplate` and `#[HttpExchange]` path variables: `/users/{id}/orders` with `..` reached `/orders` on the target with the client's credentials.
- A request with a header line sent twice (for example two `X-Forwarded-For` lines) no longer fails with a `TypeError` in the worker and an empty response; every value is kept in order.
- Rate-limit keys are stored only as keyed hashes; client addresses, header values and user names are never stored in clear or logged, and `X-Forwarded-For` from connections that are not trusted proxies is ignored.
- The `consumes` mismatch error no longer echoes the raw request `Content-Type`; only a well-formed media type, without parameters and lowercased, is repeated, anything else reads `unsupported`.
- In problem-details mode a 5xx `detail` is sent only from an application-built `ProblemDetail`, never from an exception message, and framework 400 `detail` is built from the binding error kind and parameter name, so it never carries request values, parser text or DTO class names.
- `RestTemplate::exchange()` inside a Swoole coroutine now goes through the proxy configured on `DefaultRestClientTransport` (absolute-form for http, `CONNECT` for https); the coroutine engine connected directly and bypassed an egress proxy.
- The plain-PHP stream engine of `DefaultRestClientTransport` (used without Swoole coroutines and without cURL) no longer follows redirects, which re-sent every custom header, `Authorization` included, to the redirect target; a `3xx` is returned to the caller as the other engines already did.

### Changed
- `FailureClassifier::retryAfterMs()` also reads `Retry-After` from the HTTP failure an `AiException` wraps, so AI provider retries honour it.
- Framework error bodies (legacy JSON and problem details) carry `code`, and `incidentId` on unexpected 5xx, whose specific code goes only to the log; a refused CORS preflight answers a coded body through the error controller, a JSON encoding failure a coded JSON body, and the OpenAPI error schemas list `code` and `incidentId`. `winter.web.error.includeCode: false` restores the old bodies.
- Exception log lines from `logException()`/`logEx()` start with `[<code>] `; `winter.logging.errorCodePrefix: false` restores the old lines. The `http_error_responses` counter gains an `error_code` label.
- `DispatcherServlet::sanitizeUriForError()` is now public.
- Framework 404 and binding/consumes 400 errors reach the error controller as `HttpRestException` subclasses (`NotFoundProblemException`, `BadRequestBindingException`, `UnsupportedMediaTypeException`) instead of a plain `WinterException`; the legacy response body is unchanged.
- The `consumes` mismatch message quotes the request media type without parameters and lowercased.
- Validation, problem-details and resilience code that threw `\InvalidArgumentException`, `\LogicException` or `\OverflowException` now throws the `Winter*` subclass of the same built-in, with the same message.
- A `ResilienceRejection` `HttpRestException` (the concurrency-limit 503) is logged by the dispatcher as one INFO line with its own status, without a stack trace, and `TRACE FINISH` shows 503.
- Failures of inner retry attempts are logged at DEBUG instead of as an ERROR stack trace per attempt; aspects ordered outside an around aspect get `beginFailed(AopStopExecution)` instead of `commit()`.
- Removed the never-read `WinterAopInterceptor` state constants `INIT`, `BEGIN`, `BEGIN_FAILED`, `COMMIT` and `FAILED`.
- `VERSION.txt` is 2.4.0.
- A `#[Scheduled]` method that does not fit in `winter.task.scheduling.queueCapacity` now fails startup instead of being dropped silently.
- MCP tools are derived after the application's `WebMvcConfigurer` runs (was before), so its argument resolvers are known (a configurer can no longer look up the `McpToolRegistry` or `McpController` beans; none of the samples or modules does); a test pins that interceptors a module adds in `init()` run before the application's.
- `dev\winterframework\mcp\schema\McpSchemaDeriver`, `PhpDocTypeParser` and `McpSchemaValidator` now extend the shared schema package (deprecated names outside MCP, identical output); `McpSchemaException` extends `SchemaException` and keeps its MCP code.

## 2.3.0

### Fixed
- `OpenTelemetryWebInterceptor` no longer fails every request it is registered for (it called `HttpRequest::setAttribute()`/`getAttribute()`, which did not exist, so `postHandle()` threw and a failed `preHandle()` left the span's scope active): it now ends one server span per request in `afterCompletion()` (also on errors and vetoes), marks only 5xx and exceptions as errors (exception class, never the message), detaches its scope, contains every OpenTelemetry failure, and accepts a tracer provider in its constructor.

### Added
- `HttpRequest` attributes (`getAttribute()`, `setAttribute()`, `hasAttribute()`, `removeAttribute()`, `getAttributes()`): per-request values set by interceptors or the framework, never by the client; names starting with `winter.` are reserved (the tracing span is `winter.otel.span`).
- `HttpRequest::getCookieHeader()` rebuilds the `Cookie` header from the parsed cookies (values URL-encoded) to call another service as the same user; under Swoole the original header is not among the request headers.
- WebSockets on the HTTP port: `#[WebSocketController(path)]` beans implementing `WebSocketHandler` (`onOpen`, `onMessage`, `onClose`, optional `WebSocketErrorHandler::onError`) turn the server into a `Swoole\WebSocket\Server`; without a handler (and without `server.websocket.enabled: true`) the server is the plain HTTP server as before.
- The WebSocket upgrade runs through the app's `HandlerInterceptor`s (a `preHandle()` veto answers with its HTTP status and nothing is upgraded; `postHandle()` before the 101 so its cookies are sent; `afterCompletion()` once after `onOpen()`); unknown paths get 404, bad handshakes 400/426.
- `RequestContextPropagator` (`capture(HttpRequest): mixed` snapshot, `restore($snapshot)`, `clear()`, registered with `InterceptorRegistry::addContextPropagator()`) restores request-scoped context (tenant, user) for every WebSocket message and close, each of which runs in its own coroutine with the handshake request bound; a failing `restore()` closes the connection with 1011.
- `WebSocketSession` interface: an opaque id that is never reused (safe to store), path, handshake headers/cookies, attributes, `send()` (arrays as JSON; false when closed, `JsonException` for data that cannot be encoded), `sendBinary()`, `close(code, reason)`, `isOpen()`, and `beginWork()`/`cancelWork()` cancellation tokens so a "stop" message can cancel a long-running answer; the `WebSocketSessions` bean finds this worker's open sessions by id or attribute (`get()`, `findByAttribute()`, `sendToAttribute()`).
- `server.websocket.*` settings: `enabled`, `allowedOrigins`, `maxMessageSize` (1009 above it; must not exceed `server.swoole.package_max_length`), `idleTimeout`, `heartbeatInterval` (server pings), `maxConcurrentMessages` (1008 above it), `compression`; messages wait for `onOpen()`, `onClose()` runs exactly once, and a worker that starts exiting (reload or shutdown) closes its connections with 1001 so clients reconnect.
- WebSocket telemetry: one INFO line per open and close (never message bodies), Prometheus counters `websocket_connections_opened`, `websocket_connections_closed`, `websocket_messages_received`, `websocket_errors` labelled with the handler path.
- Streamed controller responses: `StreamingResponseEntity::of(fn(ResponseWriter $w) => ...)` writes the body in chunks as it is produced (chunked transfer, never compressed, `Content-Length` removed); `postHandle()` runs before the producer so its headers and cookies are sent, `afterCompletion()` once after the stream; `write()` returns false, `isConnected()` turns false and `getCancellationToken()` is cancelled once the client is gone; a producer failure before the first chunk renders a normal error response, after it the response ends.
- `StreamingResponseEntity::sse()` with `SseEmitter` (`event()`, `data()`, `comment()`, `retry()`, `heartbeat()`, `send(SseEvent)` to re-emit a parsed event) for `text/event-stream`; event names and ids with line breaks are rejected.
- `dev\winterframework\web\sse`: `SseEvent`, `SseParser` and `SseEmitter` shared by server and client.
- `RestTemplate::exchangeStream()` decodes a streamed response as it arrives and hands each item to a callback: `StreamDecoder::raw()`, `sse()` (ends at `[DONE]`, keeps the last event id) or `ndjson()`, or a custom `StreamDecoder`; malformed input throws `StreamDecodeException`. Returning false from the callback or cancelling the `cancel:` token stops the call (the token within about 100 ms, also while the server is silent). 4xx/5xx never reach the callback and map like `exchange()`. Inside Swoole it never blocks the worker, also with `-SWOOLE_HOOK_CURL`; proxies (CONNECT for https) and a custom `caFile` are supported. The result, `StreamExchangeResult`, reports `isCompleted()`, `isAborted()`, `isCancelled()`, bytes and items.
- `winter.rest.stream-idle-timeout` / `RestTemplate::setStreamIdleTimeout()` (default 60 s): the longest silence between two reads of a streamed response, separate from the total `winter.rest.timeout` of `exchange()`.
- `StreamingRestClientTransport::stream(StreamRequest, ...)` for custom transports; transports without it still work with `exchangeStream()` (the body is decoded at once).
- `CancellationToken` (`dev\winterframework\util\concurrent`), shared by WebSocket work, streamed responses and `exchangeStream()`; `CancellationToken::when()` cancels as soon as a condition holds.
- Test doubles in `dev\winterframework\test\web`: `TestWebSocketSession` (records frames and close) and `TestResponseWriter` (records chunks, simulates a disconnect).

### Changed
- Docker images ship Swoole 6.2.5 (was 6.2.2): crash fixes in coroutine context and server shutdown, HTTP/WebSocket parser hardening, a fix for rejected client-supplied upload file markers, and PDO-pgsql connect timeouts and query cancellation under the pgsql coroutine hook.

## 2.2.0

### Changed
- Monolog upgraded to 3.12.1 (from 2.3.5) through monolog-cascade; `psr/log` moves to 3.x and `vanilla/garden-cli` to 4.0. `logger.yml` files keep working unchanged, but custom Monolog processors, formatters and handlers now receive a `Monolog\LogRecord` object instead of an array.
- `custom_level` names in `logger.yml` now resolve through `Monolog\Level`.

## 2.1.8

### Fixed
- Routes keep every path segment in order: a `{variable}` named like a literal segment (`staff/{staff}`), a repeated literal (`x/items/x`) or a method path repeating the class prefix no longer overwrites an earlier segment. A `{variable}` repeated in one path now fails at startup.
- A class-level `#[RequestMapping(path: ['a', 'b'])]` prefixes each method path with every class path (`a/x` and `b/x`); it used to chain them into `b/a/x`. An empty class path maps the method path unprefixed.
- Migrations (`DirectoryScanner::scanForSqlFiles()` / `scanForJsonFiles()`) run version folders in natural order: `1.9.0` before `1.10.0` (a plain string sort ran `1.10.0` first).

### Added
- CORS (`winter.web.cors.*`, off unless `allowedOrigins` is set): the dispatcher answers a preflight `OPTIONS` request before routing and authentication (`204` with `Access-Control-Allow-*`, or `403` without CORS headers), and adds `Access-Control-Allow-Origin`, `Vary: Origin` and optional credentials/expose headers to responses for allowed origins. Origins match exactly, `null` never matches, and `*` with `allowCredentials` is refused. `#[CrossOrigin(origins, methods, headers, exposedHeaders, allowCredentials, maxAge)]` on a controller class or method overrides the global policy field by field (method over class over global); a preflight uses the policy of the route it asks about.
- MySQL Docker image `suvera/winter-boot-mysql`: the runtime image with `pdo_mysql`, `mysqli` and the `mysql` client (for `useCli: true` migrations) in place of `pdo_pgsql`, `pgsql` and `psql`. `build/docker/build.sh` builds all images (`--db=pgsql|mysql` and `--hookall=0|1` narrow it).
- `-hookall` Docker images (`suvera/winter-boot-hookall`, `suvera/winter-boot-mysql-hookall`) for apps running with `hook_flags: SWOOLE_HOOK_ALL`: Swoole is built with native cURL (`curl_multi` crashed the worker under the emulated hook) and, for PostgreSQL, the pgsql coroutine driver, so PDO-pgsql queries no longer block the worker.

## 2.1.7

### Added
- MCP resources: `#[McpResource(uri: ...)]` on a `#[Service]`/`#[Component]` method serves a fixed resource (`config://app`) or a URI template (`site://{domain}/summary/{range}`, placeholders bound to the parameters of the same name) through `resources/list`, `resources/templates/list` and `resources/read`; an optional `listMethod` names the concrete resources for the caller, and `McpResourceNotFoundException` answers "Resource not found" (-32002).
- MCP prompts: `#[McpPrompt]` on a `#[Service]`/`#[Component]` method serves it through `prompts/list` and `prompts/get`; its string parameters are the prompt's arguments, and it returns one user message or a list of `['role', 'text']` messages.
- `McpToolContext::getArguments()` / `getArgument()` and `getOutcome()` (`ok`, `tool_error`, `denied`, `internal`, set before `afterCall()`): the tool call's validated arguments and how it ended, e.g. for audit logs and metrics in a `McpToolInterceptor`.
- `winter.mcp.serverTitle`: sets `serverInfo.title`. `initialize` now advertises resources and prompts when the application has them.

## 2.1.6

### Fixed
- `#[Value]`: configured values (`$env`, `$ini`, yml) and defaults are converted by meaning: `"false"`, `"no"`, `"off"` and `"0"` are `false` for a `bool` (they were `true`), and an `int`/`float` that isn't a number stops startup with an error naming the key, the property and where to fix it, without the value.
- Expected client errors no longer log as server failures: a 4xx `HttpRestException` logs one INFO line (status and route, no stack trace or message), unbindable query/body input logs at DEBUG, and unknown URIs at INFO; server errors still log at ERROR with the trace.
- Request parameter cast errors read `Parameter "limit": Cannot assign a value of type string to type "int"` instead of `Parameter "int" cannot be assigned to "STRING"`, and DTO property errors name the property.
- `#[Transactional]`: the per-call "Transaction started" / "Committing" messages log at DEBUG, and a method's exception is no longer logged with a second stack trace by the aspect (one INFO line says whether the transaction rolled back).
- `#[Lockable]` with the default local lock manager now excludes concurrent requests in the same worker: every caller gets its own lock handle (one shared handle let a second coroutine "acquire" a lock the first one held, so both ran the method).
- `#[Lockable(lockManager: 'beanName')]` accepts a bean name as documented (it failed at startup unless the value was a class name), and `waitMilliSecs` is honored (it was ignored). Waiting yields only the waiting coroutine.
- Lock managers no longer keep an entry for every lock name ever used; the resolved lock name (which can contain argument values) logs at DEBUG, and a guarded method's exception is not logged a second time.

### Added
- Distributed `#[Lockable]` locking: `PdoLockManager` (`dev\winterframework\pdbc\lock`) keeps leases in a database table on an isolated connection, so locks are visible across pods at once, even inside a transaction. `StoreLockManager` + the `LockStore` interface let any shared store back `#[Lockable]` (used by `RedisLockManager` in winter-data-redis and `DbalLockManager` in winter-doctrine).

## 2.1.5

### Added
- MCP tools: `#[McpTool]` on a `#[RestController]` endpoint or a `#[Service]`/`#[Component]` method serves it as a Model Context Protocol tool on `POST <context-path>/mcp` (registered only when a tool exists). Names, input/output schemas and hints are derived from the signature, PHPDoc and HTTP method, and undescribable inputs fail at boot; REST tools run through the normal dispatcher, so interceptors and AOP apply. Optional `winter.mcp.*` keys: `path`, `serverName`, `instructions`, `allowedOrigins`, `maxBodyBytes`.

### Changed
- `DispatcherServlet::dispatch()` restores the previously bound request/response instead of clearing them, and the "end the process after answering" rule is now `HttpRequest::exitsAfterResponse()` (`false` for Swoole and in-process requests). No change for HTTP traffic.

## 2.1.4

### Fixed
- PDO connections closed by the pool (idle timeout, failed reset) now really disconnect. PHP frees a PDO handle only with its last reference, and a `PDOStatement` left in an uncollected reference cycle kept the database session open after the pool had forgotten it, so long-running workers piled up idle sessions until PostgreSQL refused new clients (`sorry, too many clients already`). `PdoConnection::close()` drops the handle before logging (which can yield under Swoole hooks) and collects pending cycles.

## 2.1.2

### Added
- Worker lifecycle hooks: `#[OnWorkerStart]` / `#[OnWorkerStop]` on a `#[Component]`/`#[Service]` implementing `WorkerStartEvent` / `WorkerStopEvent` run in every HTTP and task worker as it starts or stops.
- `winter.web.json.prettyPrint` (default `false`): set `true` to render JSON responses indented instead of compact. Responses were always indented before; the default is now compact.

### Changed
- Default database pool cap (`winter.coroutine.db.maxConnections` / `connection.maxConnections`) lowered from 50 to 10 per worker, so a few workers stay under PostgreSQL's default `max_connections` of 100.
- `#[Async]` enqueue/processing messages log at `DEBUG` instead of `INFO`.
- KV and queue store clients: inside a coroutine each call now uses its own non-blocking `Swoole\Coroutine\Client` connection (idle ones are reused) instead of one blocking per-worker socket; the undocumented `$client` magic property and the `connect()`/`recvFrame()` methods are gone.

### Fixed
- Actuator `/health` answers 503 when the aggregated status is `DOWN` or `OUT_OF_SERVICE`, so probes and load balancers that read only the status code see the failure.
- Prometheus: `incr`/`incrBy`/`decr`/`decrBy`/`observe`/`startTimer` initialise the registry, so `http_request_duration` and app metrics recorded before a worker's first scrape are no longer dropped.
- Startup no longer aborts when a scanned namespace directory is missing (e.g. an empty folder git did not keep); it is skipped with a warning.
- HTTP headers: name lookups are case-insensitive, so `getFirstHeader('user-agent')` finds the `User-Agent` header (and `#[RequestParam(source: 'header')]` binds regardless of case); adding a name that differs only in case appends to the same header.
- KV and queue store clients: concurrent coroutines in one worker no longer block the worker or read each other's replies from the shared socket.
- Routes: literal path segments may contain dots (`/robots.txt`, `/assets/snow.min.js`); `.` and `..` segments stay rejected.
- `server.port` (and `server.address`) set from `$env.X` are converted to the types Swoole needs, so a port from the environment no longer fails startup; `server.swoole.*` values that are integer or `true`/`false` strings get native types.
- Startup banner: the Winter Boot version now comes from the installed Composer release tag when there is one, falling back to `VERSION.txt`; releases up to 2.1.0 shipped a stale `VERSION.txt` and showed `1.0.0-dev`.

## 2.1.1

### Changed
- Native extension: its version (`phpversion('winter_boot')`, `php --ri winter_boot`) now comes from the repo-root `VERSION.txt` at `configure` time instead of a hardcoded `PHP_WINTER_BOOT_VERSION`, so it always matches the framework version.

### Removed
- Native extension: `deferred()` / `defered()` are removed. Their Zend Observer hook left `EG(current_observed_frame)` pointing into freed coroutine stacks whenever a Swoole coroutine yielded (Swoole only carries observer state across switches with `swoole.enable_fiber_mock=1`), crashing PHP at shutdown. Use `try`/`finally` for cleanup. The extension now registers no observer handlers.

### Fixed
- OpenSearch migrations: connections read from module config files (e.g. `opensearch-config.yml`) now resolve `$env.X`, `$ini.key` and `a || b` expressions like module configs at app boot; previously the raw strings were used (literal `$ini.*` credentials, and `"$env.X || false"` read as a truthy `ssl_verification`). An unresolvable reference now fails the migration.
- Native extension: values supplied by `stopExecution()` (e.g. a `#[Cacheable]` hit) are verified against nullable, union, DNF, `callable`, `iterable` and `static` return types correctly. Before, `?Dto` rejected a `Dto`, `array|ResponseEntity` rejected both, `int|Foo|Bar` rejected an int, `string|false` accepted `true`, and a DNF member accepted any value.
- Native extension: a skipped call (stop value, `begin()` throwing, or a rejected value) no longer corrupts the heap, leaks its arguments, or leaves the engine pointing at the dead frame. The last could make the caller loop forever on its next exception.
- AOP: `#{param}` templates on controller endpoints (e.g. `#[Lockable(name: "order-#{id}")]`) now resolve the argument; aspects on endpoints received name-keyed arguments and read them by position, so every request shared one lock / cache key. Endpoint aspects now get arguments in declaration order, like every other AOP call; this changes the `@Cacheable` keys of controller endpoints once.
- AOP: when an aspect's `begin()` fails, the aspects already begun each get `beginFailed()` with their own context and the original exception; previously the failing aspect was called once per context and a throwing handler replaced the exception for the rest. A throwing `failed()` handler no longer replaces the exception for later aspects either.
- AOP: an AOP attribute on a `#[RestController]` method that is not a request-mapped endpoint now logs a startup warning; such advice never runs because controllers are not proxied.
- Testing: added `IdleCheckRegistry::disableTimer()` so a test bootstrap that builds an application context without starting the server can stop the datasource idle-check timer; otherwise the pending Swoole timer keeps the process alive after the last test (see the user-docs testing page).
- Transactions: transaction state is now per coroutine, so concurrent requests no longer join or complete each other's transactions.
- Transactions: `REQUIRES_NEW` and `NOT_SUPPORTED` now run on a separate connection instead of committing or joining the outer transaction.
- Transactions: `@Transactional(noRollbackFor: ...)` now commits instead of leaving the transaction open.
- PDBC: `PdbcTemplate::update()` no longer throws a TypeError on INSERT (generated key under integer index).
- PDBC: pooled connections are rolled back before reuse, so a request can no longer inherit another request's open transaction.
- PDBC: a failed connection checkout inside a coroutine now throws `CannotGetConnectionException` instead of sharing the process connection.
- PDBC: `maxConnections` is no longer exceeded by concurrent checkouts while connections are opening.
- `CoroutineScopedPool` fails closed on create failure instead of handing a coroutine the shared delegate.
- Cache: `InMemoryCache` eviction no longer renumbers integer-like keys (wrong value for wrong key).
- Cache: `InMemoryCache::getOrProvide()` now honours `maximumSize`.
- Cache: default cache keys include the class and every argument value (arrays/objects no longer collide; long keys are hashed, not truncated).
- Cache: `@Cacheable` treats an entry that expires between `has()` and `get()` as a miss instead of returning null.
- Sessions: an unknown or expired session id from the client is replaced with a new id (session fixation).
- Web: the route cache is capped (`MAX_CACHED_PATHS`), so random path values cannot grow memory without bound.
- Web: the `http_request_duration` metric is labelled with the route template, not the raw URI.
- Web: interceptor patterns also match the slash-normalised URI, closing a `//admin` bypass.
- Web: the context path is stripped only on a segment boundary (`api` no longer matches `apiary`).
- Web: a bound `null` argument no longer fails with "Missing parameter".
- Web: a `ControllerInterceptor` veto now renders and runs `afterCompletion()` instead of exiting.
- Binding: static properties are never bound from request data.
- Binding: a `#[JsonProperty]` validator no longer validates the next, unannotated property.
- Binding: invalid-validator error message now names the property.
- RestTemplate: only `http`/`https` URLs are accepted (cURL limited to HTTP protocols).
- RestTemplate: `appendQuery()` keeps existing query keys verbatim and keeps the fragment.
- Migrations: `psql`, `sqlcmd` and `sqlplus` now stop on the first SQL error and report failure.
- Migrations: the CLI runner drains stdout and stderr together (no deadlock on large output).
- `LocalLock` now excludes other holders in the same process (coroutines) and has no stale-lock race.
- KV/queue servers split requests on newline (large or merged writes no longer fail) and compare tokens in constant time.
- KV/queue clients reject undecodable responses with their own exception instead of a TypeError.
- Async: a full in-memory async queue is logged as a dropped job instead of reported as enqueued.
- `RequestMappingRegistry::delete()` now removes the route from lookups.
- `Debug::exceptionBacktrace()` keeps the first stack frame.
- Native AOP: sibling beans that inherit the same advised method are all intercepted (the last bean built no longer silently disables the others' aspects).
- Native AOP: advised calls report the bean class, not the declaring parent, so inherited methods find their interceptor and `#[Async]` jobs resolve the right bean.
- PDBC: a coroutine woken by a released connection now takes it instead of opening another, so `maxConnections` is no longer exceeded.
- PDBC: `REQUIRES_NEW`/`NOT_SUPPORTED` connections count against `maxConnections`, and ending them wakes waiting coroutines. A nested one (the caller already holds a connection) never waits for a slot, so concurrent callers cannot deadlock on the pool.
- PDBC: an idle connection no longer admits a new request while the pool is at `maxConnections`.
- PDBC: `PoolExhaustedException` names the real settings (`winter.coroutine.db.maxConnections` / `connection.maxConnections`) instead of a Doctrine key.
- Beans: concurrent first requests no longer fail with a false "beans form a cycle" error when a bean's construction yields (e.g. a DataSource opening a hooked connection); the second request waits for the first build.
- Beans: a bean whose construction failed can be built again on the next lookup instead of reporting a dependency cycle forever.
- Transactions: `REQUIRES_NEW`/`NOT_SUPPORTED` on a custom DataSource without `IsolatedConnectionProvider` run on the shared connection again (with a warning) instead of throwing.
- RestTemplate: `HEAD` requests over cURL no longer wait for a body until the timeout.
- RestTemplate: a custom error handler that returns now gets the raw string body instead of a JSON-decode failure.
- `RequestMappingRegistry::delete()` of a concrete path no longer also removes the template route it matches.
- Web: routed requests no longer fail with a 500 `TypeError` in `DispatcherServlet::missingParameters()` (it now accepts `RefMethod`).
- Server: event callbacks are grouped case-insensitively, so a module's `WorkerStart` no longer replaces the framework's `workerStart` handler (workers were never registered for shutdown).
- Server: workers and the manager stay in the terminal's process group, so Ctrl+C stops every process instead of leaving workers running.

### Security
- Native extension: `winter_boot_expand_template()` now caps each *growing* substitution pass at 16 MiB and throws an `Error` instead of allocating past it. Chained pairs (a placeholder expanding to many copies of a later placeholder) grew the result geometrically from tiny input, so a small set of AOP `#{...}`/`${...}` values could exhaust memory and abort the request. Same-length and shrinking passes are never capped, and the size is checked before the multiply so it can no longer integer-overflow into an under-allocated buffer. AOP name/key expansion that hits the cap now surfaces as `AopException` with the target class, like inline-code errors.
- Actuator `configprops` and `env` mask values whose keys look secret (password, token, key, secret, ...).
- Cache aspects no longer log cache keys or cached values.
- KV/queue clients no longer log raw responses.
- Sessions: `destroy()` after `regenerateId()` also deletes the pre-rotation session row, so the old id cannot stay logged in.

### Added
- `server.swoole.hook_flags` accepts `SWOOLE_HOOK_*` names, a list of names (OR'ed) and `-NAME` removals besides a number; unknown names fail startup. Default unchanged (absent = Swoole's 0, no runtime hooks).
- `RequestSession::regenerateId()` to rotate the session id on login.
- `SessionOptions::$samesite` (default `Lax`) and `samesite` on `HttpCookie`/`ResponseEntity::withCookie()`.
- `winter.security.unserialize.allowedClasses` to restrict classes rebuilt from session, shared cache and shared queue data.
- `winter.task.async.maxConcurrency` to cap concurrent async jobs per worker (default 0 = unlimited).
- `IsolatedConnectionProvider` and `ResettableConnection` interfaces; shared `ScopedConnectionPool` trait for PDO/OCI data sources.
