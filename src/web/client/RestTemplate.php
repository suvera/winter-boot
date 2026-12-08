<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\exception\code\RestError;
use dev\winterframework\reflection\ObjectCreator;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;

/**
 * Spring-style synchronous HTTP client, available as a default bean.
 *
 * Autowire it anywhere: `#[Autowired] RestTemplate $restTemplate;`
 *
 * Mirrors Spring Boot's RestTemplate surface: URI templates
 * (`/users/{id}`), query merging, JSON request/response conversion and
 * error-status translation. Response bodies map by `$responseType`:
 * `'array'` for decoded JSON, `'string'` for the raw body, or a class name
 * for {@see ObjectCreator} mapping. 4xx responses throw
 * {@see HttpClientErrorException}, 5xx throw {@see HttpServerErrorException}.
 *
 * Threading/runtime: safe to share one instance. The underlying transport
 * ({@see DefaultRestClientTransport}) uses the coroutine client inside a
 * Swoole coroutine and cURL/streams elsewhere, so the same bean works from
 * request handlers, CLI commands and plain unit tests.
 */
class RestTemplate {
    use \dev\winterframework\util\log\Wlf4p;
    public const DEFAULT_TIMEOUT = 10.0;
    public const DEFAULT_CONNECT_TIMEOUT = 5.0;
    /**
     * Longest silence between two reads of a streamed response. Generous on
     * purpose: AI models can think for tens of seconds before the first token.
     */
    public const DEFAULT_STREAM_IDLE_TIMEOUT = 60.0;
    /** Error bodies of streamed calls are buffered up to this many bytes. */
    public const STREAM_ERROR_BODY_MAX = 1048576;

    /**
     * Desktop-browser User-Agent sent by default. Some publishers and WAFs
     * reject headerless or bot-looking clients with HTTP 403; a real browser
     * string avoids that whole failure class. Override per request or via
     * {@see setDefaultHeader()}.
     */
    public const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/126.0.0.0 Safari/537.36';

    private RestClientTransport $transport;
    private float $timeout;
    private float $connectTimeout;
    private float $streamIdleTimeout = self::DEFAULT_STREAM_IDLE_TIMEOUT;
    /** @var array<string, string> */
    private array $defaultHeaders = [];
    private ?string $basicUser = null;
    private ?string $basicPassword = null;
    private bool $throwOnError = true;
    /** @var ?callable */
    private $errorHandler = null;
    /** @var RestRequestCustomizer[] */
    private array $requestCustomizers = [];

    public function __construct(
        ?RestClientTransport $transport = null,
        float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        array $defaultHeaders = []
    ) {
        $this->transport = $transport ?? new DefaultRestClientTransport();
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
        $this->defaultHeaders = array_merge(
            [
                'Accept' => MediaType::APPLICATION_JSON,
                'Accept-Language' => 'en-US,en;q=0.9',
                'Accept-Encoding' => 'identity',
                'User-Agent' => self::DEFAULT_USER_AGENT,
            ],
            $defaultHeaders
        );
    }

    /**
     * 2.4+: adds a per-call {@see RestRequestCustomizer}, run in insertion
     * order by exchange() and exchangeStream() (and every helper built on
     * them) after the body was encoded and the headers merged. Configure at
     * boot only: a shared template is read by concurrent coroutines. `clone`
     * copies the list, so a clone can add customizers without touching the
     * original.
     */
    public function addRequestCustomizer(RestRequestCustomizer $customizer): void {
        $this->requestCustomizers[] = $customizer;
    }

    /** @return RestRequestCustomizer[] */
    public function getRequestCustomizers(): array {
        return $this->requestCustomizers;
    }

    /**
     * 2.4+: how calls carry an API version (header, query or path); null
     * stops sending one. Configure at boot only, like every setter.
     */
    public function setApiVersionInserter(?ApiVersionInserter $inserter): void {
        // An inserter already bound to a version keeps it; otherwise the current default carries over.
        if ($inserter !== null && $inserter->getVersion() === null) {
            $inserter = $inserter->withVersion($this->getApiVersionInserter()?->getVersion());
        }
        $this->bindApiVersion($inserter);
    }

    /**
     * 2.4+: the version every call sends unless {@see withApiVersion()}
     * sets another; null sends none. Boot only: per call, use withApiVersion().
     *
     * @throws RestClientException WINTER-APIVER-0007 for a value that is not a version
     */
    public function setDefaultApiVersion(?string $version): void {
        $inserter = $this->getApiVersionInserter();
        if ($inserter === null) {
            self::logDebug('setDefaultApiVersion() without an API version inserter has no effect');
            return;
        }
        $this->bindApiVersion($inserter->withVersion($version));
    }

    /**
     * 2.4+: a copy of this template that sends $version, sharing its
     * transport; this template is never changed, so it is safe on a shared
     * bean inside a request.
     *
     * @throws RestClientException WINTER-APIVER-0007 for a value that is not a version, before any I/O
     */
    public function withApiVersion(string $version): static {
        $copy = clone $this;
        $inserter = $this->getApiVersionInserter();
        if ($inserter === null) {
            self::logDebug('withApiVersion() without an API version inserter has no effect');
            return $copy;
        }
        $copy->bindApiVersion($inserter->withVersion($version));
        return $copy;
    }

    public function getApiVersionInserter(): ?ApiVersionInserter {
        foreach ($this->requestCustomizers as $customizer) {
            if ($customizer instanceof ApiVersionInserter) {
                return $customizer;
            }
        }
        return null;
    }

    /** Replaces the inserter in place (keeping its order among the customizers), or appends it. */
    private function bindApiVersion(?ApiVersionInserter $inserter): void {
        foreach ($this->requestCustomizers as $i => $customizer) {
            if ($customizer instanceof ApiVersionInserter) {
                if ($inserter === null) {
                    unset($this->requestCustomizers[$i]);
                    $this->requestCustomizers = array_values($this->requestCustomizers);
                } else {
                    $this->requestCustomizers[$i] = $inserter;
                }
                return;
            }
        }
        if ($inserter !== null) {
            $this->requestCustomizers[] = $inserter;
        }
    }

    public function getTransport(): RestClientTransport {
        return $this->transport;
    }

    public function setTimeout(float $timeout): void {
        $this->timeout = $timeout;
    }

    public function getTimeout(): float {
        return $this->timeout;
    }

    public function setConnectTimeout(float $connectTimeout): void {
        $this->connectTimeout = $connectTimeout;
    }

    public function getConnectTimeout(): float {
        return $this->connectTimeout;
    }

    /**
     * Longest wait for the next bytes of a streamed response
     * ({@see exchangeStream()}): a stream may run for any length of time
     * as long as data keeps coming. `winter.rest.stream-idle-timeout` for
     * the default bean; {@see DEFAULT_STREAM_IDLE_TIMEOUT} otherwise.
     */
    public function setStreamIdleTimeout(float $seconds): void {
        $this->streamIdleTimeout = $seconds;
    }

    public function getStreamIdleTimeout(): float {
        return $this->streamIdleTimeout;
    }

    public function setDefaultHeader(string $name, string $value): void {
        $this->removeDefaultHeader($name);
        $this->defaultHeaders[$name] = $value;
    }

    public function removeDefaultHeader(string $name): void {
        foreach (array_keys($this->defaultHeaders) as $existing) {
            if (strtolower($existing) === strtolower($name)) {
                unset($this->defaultHeaders[$existing]);
            }
        }
    }

    public function setBasicAuth(string $username, string $password): void {
        $this->basicUser = $username;
        $this->basicPassword = $password;
    }

    public function clearBasicAuth(): void {
        $this->basicUser = null;
        $this->basicPassword = null;
    }

    /**
     * When true (default, like Spring), 4xx/5xx responses throw. When false,
     * they are returned as entities with the raw string body instead.
     */
    public function setThrowOnError(bool $throw): void {
        $this->throwOnError = $throw;
    }

    /**
     * Custom error hook, mirroring Spring's ResponseErrorHandler. It is
     * called for every 4xx/5xx response instead of throwing:
     * `fn(string $method, string $url, int $status, string $body, array $headers): void`.
     * It may throw its own exception; if it returns, the call yields an
     * entity with the raw string body.
     */
    public function setErrorHandler(?callable $handler): void {
        $this->errorHandler = $handler;
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars values for {placeholders}
     * @param array<string, string> $headers extra headers for this call
     * @param array<string, string|int|float|bool> $query merged over the url query
     */
    public function getForObject(
        string $url,
        string $responseType = 'array',
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): mixed {
        return $this->exchange('GET', $url, HttpEntity::withHeaders($headers), $responseType, $uriVars, $query)
            ->getBody();
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function getForEntity(
        string $url,
        string $responseType = 'array',
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): ResponseEntity {
        return $this->exchange('GET', $url, HttpEntity::withHeaders($headers), $responseType, $uriVars, $query);
    }

    /**
     * Array/object bodies are JSON-encoded; strings go out verbatim.
     *
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function postForObject(
        string $url,
        mixed $body,
        string $responseType = 'array',
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): mixed {
        return $this->exchange('POST', $url, new HttpEntity($body, $headers), $responseType, $uriVars, $query)
            ->getBody();
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function postForEntity(
        string $url,
        mixed $body,
        string $responseType = 'array',
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): ResponseEntity {
        return $this->exchange('POST', $url, new HttpEntity($body, $headers), $responseType, $uriVars, $query);
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function put(
        string $url,
        mixed $body,
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): void {
        $this->exchange('PUT', $url, new HttpEntity($body, $headers), 'string', $uriVars, $query);
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function delete(
        string $url,
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): void {
        $this->exchange('DELETE', $url, HttpEntity::withHeaders($headers), 'string', $uriVars, $query);
    }

    /**
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string> $headers
     * @param array<string, string|int|float|bool> $query
     */
    public function headForHeaders(
        string $url,
        array $uriVars = [],
        array $headers = [],
        array $query = []
    ): HttpHeaders {
        $entity = $this->exchange('HEAD', $url, HttpEntity::withHeaders($headers), 'string', $uriVars, $query);
        return $entity->getHeaders();
    }

    /**
     * Full-control call, mirroring Spring's exchange(): any method with an
     * optional {@see HttpEntity} (headers + body) and a response type.
     *
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string|int|float|bool> $query
     */
    public function exchange(
        string $method,
        string $url,
        ?HttpEntity $entity,
        string $responseType = 'array',
        array $uriVars = [],
        array $query = []
    ): ResponseEntity {
        $method = strtoupper($method);
        $entity = $entity ?? HttpEntity::empty();

        $targetUrl = self::appendQuery(self::expandUri($url, $uriVars), $query);
        [$payload, $requestHeaders] = $this->encodeBody($entity);
        [$targetUrl, $requestHeaders] = $this->customize($method, $targetUrl, $requestHeaders);

        $result = $this->transport->request(
            $method,
            $targetUrl,
            $requestHeaders,
            $payload,
            $this->timeout,
            $this->connectTimeout
        );

        $status = (int)($result['status'] ?? 0);
        /** @var array<string, string[]> $responseHeaders */
        $responseHeaders = $result['headers'] ?? [];
        $responseBody = (string)($result['body'] ?? '');

        if ($status >= 400) {
            $this->handleError($method, $targetUrl, $status, $responseHeaders, $responseBody);
            // Reached only when the response was not turned into an
            // exception: the caller gets the raw string body, never a decode.
            return self::toEntity($status, $responseHeaders, $responseBody);
        }

        return self::toEntity($status, $responseHeaders, self::convertBody($responseBody, $responseType));
    }

    /**
     * Streaming call: the response body is decoded as it arrives and each
     * item goes to $onItem, instead of being returned whole (an AI model's
     * token stream, server-sent events, JSON lines).
     *
     * - $decoder turns bytes into items: {@see StreamDecoder::raw()} (the
     *   default, string chunks), {@see StreamDecoder::sse()} (SseEvent; ends
     *   at `[DONE]`), {@see StreamDecoder::ndjson()} (one decoded JSON value
     *   per line), or your own. Malformed input throws
     *   {@see StreamDecodeException}.
     * - `$onItem(mixed $item): bool|null` returning false stops reading and
     *   closes the connection; the result then reports isAborted().
     * - $cancel stops the call within about 100 ms of cancel(), also while
     *   the server sends nothing (isCancelled()). Neither is an error.
     * - Status and headers are known before the first byte: a 4xx/5xx
     *   response never reaches $onItem; its body (up to
     *   {@see STREAM_ERROR_BODY_MAX} bytes) is mapped exactly like
     *   {@see exchange()}.
     * - {@see setStreamIdleTimeout()} (default 60 s) is the longest wait for
     *   the next bytes, not a total budget; the connect timeout applies as
     *   for exchange(). setTimeout() (the total for exchange()) does not
     *   apply. Exceeding either throws {@see RestClientTimeoutException}.
     * - Inside a Swoole coroutine it never blocks the worker (Swoole's
     *   coroutine socket, not curl). Redirects are not followed;
     *   `Accept-Encoding: identity` is always requested.
     *
     * Transports without {@see StreamingRestClientTransport} still work: the
     * whole body is decoded at once after it arrived.
     *
     * @param callable(mixed): (bool|null) $onItem
     * @param array<string, string|int|float|bool> $uriVars
     * @param array<string, string|int|float|bool> $query
     * @throws RestClientException
     */
    public function exchangeStream(
        string $method,
        string $url,
        ?HttpEntity $entity,
        callable $onItem,
        ?StreamDecoder $decoder = null,
        ?CancellationToken $cancel = null,
        array $uriVars = [],
        array $query = []
    ): StreamExchangeResult {
        $method = strtoupper($method);
        $entity = $entity ?? HttpEntity::empty();
        $decoder = $decoder ?? StreamDecoder::raw();

        $targetUrl = self::appendQuery(self::expandUri($url, $uriVars), $query);
        [$payload, $requestHeaders] = $this->encodeBody($entity);
        [$targetUrl, $requestHeaders] = $this->customize($method, $targetUrl, $requestHeaders);

        $status = 0;
        /** @var array<string, string[]> $responseHeaders */
        $responseHeaders = [];
        $errorBody = '';
        $aborted = false;
        $completed = false;
        $bytes = 0;
        $items = 0;

        $emit = function (iterable $decoded) use (&$aborted, &$items, $onItem): bool {
            foreach ($decoded as $item) {
                $items++;
                if ($onItem($item) === false) {
                    $aborted = true;
                    return false;
                }
            }
            return true;
        };
        $decode = function (callable $step) use ($method, $targetUrl): iterable {
            try {
                return $step();
            } catch (\Throwable $e) {
                // The message names the call only: never the body content.
                throw new StreamDecodeException(
                    'Could not decode the streamed response of ' . $method . ' '
                    . self::sanitizeUrl($targetUrl) . ' (' . $e::class . ')', 0, $e
                );
            }
        };
        $deliver = function (string $chunk) use (
            &$status, &$errorBody, &$bytes, &$completed, $emit, $decode, $decoder, $cancel
        ): bool {
            if ($status >= 400) {
                $room = self::STREAM_ERROR_BODY_MAX - strlen($errorBody);
                $errorBody .= substr($chunk, 0, max(0, $room));
                // Enough of the error body: stop reading the rest.
                return strlen($errorBody) < self::STREAM_ERROR_BODY_MAX;
            }
            $bytes += strlen($chunk);
            if (!$emit($decode(fn() => $decoder->feed($chunk)))) {
                return false;
            }
            if ($decoder->isDone()) {
                $completed = true;
                return false;
            }
            return !$cancel?->isCancelled();
        };

        if ($cancel?->isCancelled()) {
            $result = new StreamExchangeResult();
            self::fillEntity($result, 0, [], null);
            $result->setStreamOutcome(false, true, false, 0, 0);
            return $result;
        }

        if ($this->transport instanceof StreamingRestClientTransport) {
            $this->transport->stream(
                new StreamRequest(
                    $method,
                    $targetUrl,
                    $requestHeaders,
                    $payload,
                    $this->streamIdleTimeout,
                    $this->connectTimeout,
                    $cancel
                ),
                function (int $code, array $headers) use (&$status, &$responseHeaders): void {
                    $status = $code;
                    $responseHeaders = $headers;
                },
                $deliver
            );
        } else {
            $result = $this->transport->request(
                $method,
                $targetUrl,
                $requestHeaders,
                $payload,
                $this->streamIdleTimeout,
                $this->connectTimeout
            );
            $status = (int)($result['status'] ?? 0);
            $responseHeaders = $result['headers'] ?? [];
            $whole = (string)($result['body'] ?? '');
            if ($whole !== '') {
                $deliver($whole);
            }
        }

        $result = new StreamExchangeResult();
        if ($status >= 400) {
            $this->handleError($method, $targetUrl, $status, $responseHeaders, $errorBody);
            self::fillEntity($result, $status, $responseHeaders, $errorBody);
            return $result;
        }
        $cancelled = !$aborted && !$completed && $cancel !== null && $cancel->isCancelled();
        if (!$aborted && !$completed && !$cancelled) {
            // The server ended the body: deliver what the decoder still holds.
            if ($emit($decode(fn() => $decoder->finish()))) {
                $completed = true;
            }
        }
        self::fillEntity($result, $status, $responseHeaders, null);
        $result->setStreamOutcome($aborted, $cancelled, $completed, $bytes, $items);
        return $result;
    }
    /**
     * @param array<string, string[]> $responseHeaders
     * @throws HttpStatusCodeException
     */
    private function handleError(
        string $method,
        string $url,
        int $status,
        array $responseHeaders,
        string $responseBody
    ): void {
        if ($this->errorHandler !== null) {
            ($this->errorHandler)($method, $url, $status, $responseBody, $responseHeaders);
            return;
        }
        if (!$this->throwOnError) {
            return;
        }
        $statusText = self::reasonPhrase($status);
        if ($status >= 500) {
            throw new HttpServerErrorException(
                $status, $statusText, $responseHeaders, $responseBody, $method, $url
            );
        }
        throw new HttpClientErrorException(
            $status, $statusText, $responseHeaders, $responseBody, $method, $url
        );
    }

    /** @return array{0: ?string, 1: array<string, string>} */
    private function encodeBody(HttpEntity $entity): array {
        $headers = $this->mergeHeaders($entity->getHeaders());
        $body = $entity->getBody();

        if ($body === null) {
            return [null, $headers];
        }

        if (is_string($body)) {
            return [$body, $headers];
        }

        try {
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new RestClientException('Could not JSON-encode request body.', 0, $e);
        }
        if (!self::hasHeader($headers, 'Content-Type')) {
            $headers['Content-Type'] = MediaType::APPLICATION_JSON;
        }
        return [$payload, $headers];
    }

    /**
     * Runs the request customizers; a changed scheme, host or port, or a
     * header with CR/LF, is refused before anything is sent.
     *
     * @param array<string, string> $headers
     * @return array{0: string, 1: array<string, string>}
     */
    private function customize(string $method, string $url, array $headers): array {
        if ($this->requestCustomizers === []) {
            return [$url, $headers];
        }
        $spec = new RestRequestSpec($method, $url, $headers);
        foreach ($this->requestCustomizers as $customizer) {
            $spec = $customizer->customize($spec);
        }
        RestRequestSpec::assertSameDestination($url, $spec->url);
        foreach ($spec->headers as $name => $value) {
            RestRequestSpec::assertNoCrlf((string)$name, (string)$value);
        }
        return [$spec->url, $spec->headers];
    }

    /** @param array<string, string> $extra */
    private function mergeHeaders(array $extra): array {
        $merged = $this->defaultHeaders;
        foreach ($extra as $name => $value) {
            self::assertNoCrlf((string)$name, (string)$value);
            foreach (array_keys($merged) as $existing) {
                if (strtolower($existing) === strtolower((string)$name)) {
                    unset($merged[$existing]);
                }
            }
            $merged[(string)$name] = (string)$value;
        }
        if ($this->basicUser !== null && $this->basicPassword !== null
            && !self::hasHeader($merged, 'Authorization')) {
            $merged['Authorization'] = 'Basic '
                . base64_encode($this->basicUser . ':' . $this->basicPassword);
        }
        return $merged;
    }

    /** @param array<string, string> $headers */
    private static function hasHeader(array $headers, string $name): bool {
        foreach (array_keys($headers) as $existing) {
            if (strtolower((string)$existing) === strtolower($name)) {
                return true;
            }
        }
        return false;
    }

    private static function assertNoCrlf(string $name, string $value): void {
        if (str_contains($name, "\r") || str_contains($name, "\n")
            || str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new RestClientException('Invalid header: header names and values must not contain CR/LF');
        }
    }

    /**
     * Replaces {placeholders} with rawurlencoded values. Unknown placeholders
     * fail closed instead of sending a half-built URL.
     *
     * @param array<string, string|int|float|bool> $vars
     */
    public static function expandUri(string $url, array $vars): string {
        if ($vars === [] && !str_contains($url, '{')) {
            return $url;
        }
        $missing = [];
        $dotSegment = [];
        $expanded = preg_replace_callback(
            '#\{([A-Za-z0-9_]+)\}#',
            function (array $m) use ($vars, &$missing, &$dotSegment): string {
                if (!array_key_exists($m[1], $vars)) {
                    $missing[] = $m[1];
                    return $m[0];
                }
                $value = $vars[$m[1]];
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $value = (string)$value;
                if ($value === '.' || $value === '..') {
                    // rawurlencode() keeps dots: the target would resolve /users/../orders to /orders.
                    $dotSegment[] = $m[1];
                }
                return rawurlencode($value);
            },
            $url
        );
        if ($dotSegment !== []) {
            throw (new RestClientException('URI variable ' . implode(', ', $dotSegment)
                . ' is "." or "..", which would change the request path'))
                ->withWinterErrorCode(RestError::DOT_SEGMENT);
        }
        if ($missing !== []) {
            throw new RestClientException(
                'Missing URI variables for url template: ' . implode(', ', $missing)
            );
        }
        return (string)$expanded;
    }

    /** @param array<string, string|int|float|bool> $query */
    public static function appendQuery(string $url, array $query): string {
        if ($query === []) {
            return $url;
        }
        if (parse_url($url) === false) {
            throw new RestClientException('Invalid request url: ' . self::sanitizeUrl($url));
        }

        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $base = $url;
        $existing = '';
        $pos = strpos($url, '?');
        if ($pos !== false) {
            $base = substr($url, 0, $pos);
            $existing = substr($url, $pos + 1);
        }

        // Keep existing pairs verbatim (parse_str() would rename "user.id"
        // to "user_id"); drop only those overridden by $query.
        $kept = [];
        foreach ($existing === '' ? [] : explode('&', $existing) as $pair) {
            if ($pair === '') {
                continue;
            }
            $name = urldecode(explode('=', $pair, 2)[0]);
            $root = explode('[', $name, 2)[0];
            if (array_key_exists($name, $query) || array_key_exists($root, $query)) {
                continue;
            }
            $kept[] = $pair;
        }
        $added = http_build_query($query);
        if ($added !== '') {
            $kept[] = $added;
        }
        $qs = implode('&', $kept);
        return ($qs !== '' ? $base . '?' . $qs : $base) . $fragment;
    }

    /**
     * Query- and fragment-stripped URL for exceptions and logs: query values
     * routinely carry tokens and secrets, so they never appear in messages.
     */
    public static function sanitizeUrl(string $url): string {
        $parts = parse_url($url);
        if ($parts === false) {
            return '(invalid url)';
        }
        $out = '';
        if (isset($parts['scheme'])) {
            $out .= $parts['scheme'] . '://';
        }
        if (isset($parts['host'])) {
            $out .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $out .= ':' . $parts['port'];
        }
        $out .= $parts['path'] ?? '/';
        return $out;
    }

    private static function convertBody(string $body, string $responseType): mixed {
        if ($responseType === 'string') {
            return $body;
        }
        if ($body === '') {
            return null;
        }
        if ($responseType === 'array') {
            try {
                return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                throw new RestClientException('Could not JSON-decode response body.', 0, $e);
            }
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new RestClientException('Could not JSON-decode response body.', 0, $e);
        }
        if (!is_array($decoded)) {
            throw new RestClientException(
                'Cannot map response body to ' . $responseType . ': expected a JSON object or array.'
            );
        }
        try {
            return ObjectCreator::createObject($responseType, $decoded);
        } catch (\Throwable $e) {
            throw new RestClientException(
                'Cannot map response body to ' . $responseType . '.', 0, $e
            );
        }
    }

    /** @param array<string, string[]> $headers */
    private static function toEntity(int $status, array $headers, mixed $body): ResponseEntity {
        return self::fillEntity(new ResponseEntity(), $status, $headers, $body);
    }

    /** @param array<string, string[]> $headers */
    private static function fillEntity(ResponseEntity $entity, int $status, array $headers, mixed $body): ResponseEntity {
        $entity->withStatus(self::toHttpStatus($status));
        $httpHeaders = new HttpHeaders();
        foreach ($headers as $name => $values) {
            $first = true;
            foreach ((array)$values as $value) {
                if ($first) {
                    $first = false;
                    $httpHeaders->set((string)$name, (string)$value);
                } else {
                    $httpHeaders->add((string)$name, (string)$value);
                }
            }
        }
        $entity->setHeaders($httpHeaders);
        $entity->setBody($body);
        return $entity;
    }

    private static function toHttpStatus(int $status): HttpStatus {
        try {
            // @: getStatus() reads a static map with no has() guard, so an
            // exotic code raises a warning before the TypeError we catch.
            return @HttpStatus::getStatus($status);
        } catch (\Throwable) {
            return new HttpStatus($status, '');
        }
    }

    private static function reasonPhrase(int $status): string {
        try {
            return @HttpStatus::getStatus($status)->getReasonPhrase();
        } catch (\Throwable) {
            return '';
        }
    }
}
