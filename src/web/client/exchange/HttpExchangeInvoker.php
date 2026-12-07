<?php
declare(strict_types=1);

namespace dev\winterframework\web\client\exchange;

use BackedEnum;
use Closure;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\exception\builtin\WinterUnexpectedValueException;
use dev\winterframework\resilience\retry\RetryContext;
use dev\winterframework\resilience\retry\RetryPolicyRegistry;
use dev\winterframework\schema\JsonValueCodec;
use dev\winterframework\util\concurrent\CancellationToken;
use dev\winterframework\web\client\HttpClientErrorException;
use dev\winterframework\web\client\HttpEntity;
use dev\winterframework\web\client\HttpServerErrorException;
use dev\winterframework\web\client\HttpStatusCodeException;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\StreamDecoder;
use dev\winterframework\web\http\HttpHeaders;
use Throwable;

/**
 * Runs the calls of one #[HttpExchange] client (2.4+); the generated proxy
 * forwards every method here. Holds only frozen boot-time data: per-call
 * state (request, response, retry and stream progress) lives in locals of
 * one invoke(), so concurrent coroutines of a worker never share it.
 *
 * One call, outermost first: #[Retryable] (doc 04's RetryExecutor) → the
 * group's HttpClientInterceptor chain → RestTemplate::exchange() or
 * exchangeStream() on the group's own template, where its
 * RestRequestCustomizers run. Error statuses come back as a ClientResponse;
 * inside a retry they are thrown as the HttpClientErrorException /
 * HttpServerErrorException RestTemplate itself throws, so doc 04's
 * FailureClassifier decides exactly as for direct RestTemplate callers.
 */
final class HttpExchangeInvoker {

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param HttpClientGroup|Closure(): HttpClientGroup $group the frozen group, or a lookup of it
     *        (a client bean may be created before the groups are built at boot)
     * @param Closure(): RetryPolicyRegistry $retryRegistry
     */
    public function __construct(
        private readonly ExchangeClientDefinition $definition,
        private readonly HttpClientGroup|Closure $group,
        private readonly Closure $retryRegistry,
    ) {
    }

    public function getDefinition(): ExchangeClientDefinition {
        return $this->definition;
    }

    public function getGroup(): HttpClientGroup {
        return $this->group instanceof HttpClientGroup ? $this->group : ($this->group)();
    }

    /**
     * @param array<int, mixed> $args the method's arguments in declaration order
     * @param int|null $passed how many the caller passed (func_num_args()); later ones hold defaults
     */
    public function invoke(string $method, array $args, ?int $passed = null): mixed {
        $m = $this->definition->methods[$method] ?? null;
        if ($m === null) {
            throw new RestClientException('Unknown HTTP client method ' . $method)
                ->withWinterErrorCode(HttpClError::UNSUPPORTED_SIGNATURE);
        }
        $passed ??= count($args);
        $group = $this->getGroup();
        [$request, $cancel, $onItem, $decoder] = $this->buildRequest($m, $group, $args, $passed);
        if (!$m->isStream() && $cancel !== null && $cancel->isCancelled()) {
            throw new RestClientException('HTTP client call ' . $m->shortKey() . ' cancelled before it was sent')
                ->withWinterErrorCode(HttpClError::CALL_CANCELLED);
        }

        $progress = new StreamProgress();
        $terminal = self::terminal($m, $group->template, $progress, $onItem, $decoder, $cancel);
        $chain = self::chain($group->interceptors, $terminal);

        $registry = null;
        if ($m->retryable !== null && $m->idempotent) {
            $registry = ($this->retryRegistry)();
            if (!$registry->isEnabled()) {
                $registry = null;
            }
        }

        if ($registry === null) {
            return self::finish($m, $group, $request, $chain->execute($request));
        }

        $policy = $registry->resolve($m->retryable, $m->key());
        $last = null;
        $lastStatus = null;
        try {
            $outcome = $registry->executor()->run(
            $m->retryable->name !== '' ? $m->retryable->name : $m->key(),
            $policy,
            function (RetryContext $rc) use ($chain, $request, $progress, &$last, &$lastStatus): array {
                try {
                    $response = $chain->execute($request);
                } catch (Throwable $t) {
                    // Transport failures and timeouts from the terminal step stay retryable
                    // (until a stream delivered items); anything else ends the call.
                    if ($t === $progress->terminalError && !$progress->delivered) {
                        throw $t;
                    }
                    return ['abort' => $t];
                }
                $last = $response;
                if ($response->status >= 400 && !$progress->delivered) {
                    throw $lastStatus = self::statusException($request, $response);
                }
                return ['response' => $response];
            },
            null,
            $registry->listeners()
            );
        } catch (HttpStatusCodeException $e) {
            // Retries ended on an error status: handle its response as without retry
            // (error mapper, nullOn404, throwOnError: false).
            if ($e === $lastStatus && $last !== null) {
                return self::finish($m, $group, $request, $last);
            }
            throw $e;
        }
        if (isset($outcome['abort'])) {
            throw $outcome['abort'];
        }
        return self::finish($m, $group, $request, $outcome['response']);
    }

    private static function finish(ExchangeMethod $m, HttpClientGroup $group, ClientRequest $request, ClientResponse $response): mixed {
        if ($response->status >= 400) {
            $mapped = $group->errorMapper?->map($response, $request);
            if ($mapped !== null) {
                throw $mapped;
            }
            if ($m->nullOn404 && $response->status === 404) {
                return null;
            }
            if (!$group->throwOnError && $m->returnsEntity()) {
                return ResponseMapper::errorEntity($response);
            }
            throw self::statusException($request, $response);
        }
        return ResponseMapper::map($m, $response);
    }

    /** The exception RestTemplate::handleError() throws for this status. */
    public static function statusException(ClientRequest $request, ClientResponse $response): HttpStatusCodeException {
        $text = \dev\winterframework\web\http\HttpStatus::findStatus($response->status)?->getReasonPhrase() ?? '';
        if ($response->status >= 500) {
            return new HttpServerErrorException($response->status, $text, $response->headers, $response->body,
                $request->method, $request->url);
        }
        return new HttpClientErrorException($response->status, $text, $response->headers, $response->body,
            $request->method, $request->url);
    }

    /** @param HttpClientInterceptor[] $interceptors */
    private static function chain(array $interceptors, ClientExecution $terminal): ClientExecution {
        $next = $terminal;
        foreach (array_reverse($interceptors) as $interceptor) {
            $next = new class($interceptor, $next) implements ClientExecution {
                public function __construct(
                    private readonly HttpClientInterceptor $interceptor,
                    private readonly ClientExecution $next
                ) {
                }

                public function execute(ClientRequest $request): ClientResponse {
                    return $this->interceptor->intercept($request, $this->next);
                }
            };
        }
        return $next;
    }

    private static function terminal(
        ExchangeMethod $m,
        RestTemplate $template,
        StreamProgress $progress,
        ?Closure $onItem,
        ?StreamDecoder $decoderOverride,
        ?CancellationToken $cancel
    ): ClientExecution {
        return new class($m, $template, $progress, $onItem, $decoderOverride, $cancel) implements ClientExecution {
            public function __construct(
                private readonly ExchangeMethod $m,
                private readonly RestTemplate $template,
                private readonly StreamProgress $progress,
                private readonly ?Closure $onItem,
                private readonly ?StreamDecoder $decoderOverride,
                private readonly ?CancellationToken $cancel
            ) {
            }

            public function execute(ClientRequest $request): ClientResponse {
                $progress = $this->progress;
                if ($progress->delivered) {
                    throw new RestClientException('HTTP client ' . $this->m->shortKey() . ': stream already delivered'
                        . ' items; it cannot be re-executed')->withWinterErrorCode(HttpClError::STREAM_REEXECUTED);
                }
                $progress->terminalError = null;
                $entity = new HttpEntity($request->body, $request->headers);
                try {
                    if (!$this->m->isStream()) {
                        $res = $this->template->exchange($request->method, $request->url, $entity, 'string');
                        return new ClientResponse($res->getStatus()->getValue(), $res->getHeaders()->getAll(),
                            (string)$res->getBody());
                    }
                    $onItem = $this->onItem;
                    $result = $this->template->exchangeStream(
                        $request->method,
                        $request->url,
                        $entity,
                        static function (mixed $item) use ($progress, $onItem): ?bool {
                            $progress->delivered = true;
                            $r = $onItem === null ? null : $onItem($item);
                            return $r === false ? false : null;
                        },
                        $this->decoderOverride !== null ? clone $this->decoderOverride : HttpExchangeInvoker::decoderFor($this->m->decoder),
                        $this->cancel
                    );
                    return new ClientResponse($result->getStatus()->getValue(), $result->getHeaders()->getAll(), '', $result);
                } catch (HttpStatusCodeException $e) {
                    return new ClientResponse($e->getStatusCode(), $e->getResponseHeaders(), $e->getResponseBody());
                } catch (Throwable $t) {
                    $progress->terminalError = $t;
                    throw $t;
                }
            }
        };
    }

    /** A fresh decoder per call (decoders keep parse state). */
    public static function decoderFor(string $decoder): StreamDecoder {
        return match ($decoder) {
            'raw' => StreamDecoder::raw(),
            'sse' => StreamDecoder::sse(),
            'ndjson' => StreamDecoder::ndjson(),
            default => new $decoder(),
        };
    }

    /**
     * @param array<int, mixed> $args
     * @return array{0: ClientRequest, 1: ?CancellationToken, 2: ?Closure, 3: ?StreamDecoder}
     */
    private function buildRequest(ExchangeMethod $m, HttpClientGroup $group, array $args, int $passed): array {
        $pathVars = [];
        $query = [];
        $form = [];
        $headers = [];
        $cookies = [];
        $body = null;
        $hasBody = false;
        $cancel = null;
        $onItem = null;
        $decoder = null;

        if ($m->accept !== []) {
            $headers['Accept'] = implode(', ', $m->accept);
        }
        foreach ($m->headers as $name => $value) {
            self::setHeader($headers, $name, $value);
        }

        foreach ($m->bindings as $b) {
            $i = $b['index'];
            $value = $args[$i] ?? null;
            // A default the caller did not pass is not sent (only explicit values are).
            if ($i >= $passed && $b['hasDefault'] && in_array($b['kind'], [ExchangeMethod::BIND_QUERY,
                    ExchangeMethod::BIND_FORM, ExchangeMethod::BIND_HEADER, ExchangeMethod::BIND_COOKIE], true)) {
                continue;
            }
            switch ($b['kind']) {
                case ExchangeMethod::BIND_PATH:
                    if ($value === null) {
                        throw new RestClientException('Path variable "' . $b['name'] . '" of ' . $m->shortKey() . ' is null')
                            ->withWinterErrorCode(HttpClError::MISSING_ARGUMENT);
                    }
                    $pathVars[$b['name']] = self::scalar($value);
                    break;
                case ExchangeMethod::BIND_QUERY:
                    if ($value !== null) {
                        $query[$b['name']] = self::queryValue($value);
                    }
                    break;
                case ExchangeMethod::BIND_FORM:
                    if ($value !== null) {
                        $form[$b['name']] = self::queryValue($value);
                    }
                    break;
                case ExchangeMethod::BIND_HEADER:
                    if ($value !== null) {
                        self::setHeader($headers, $b['name'], self::headerValue($value));
                    }
                    break;
                case ExchangeMethod::BIND_HEADERS:
                    if ($value instanceof HttpHeaders) {
                        foreach ($value->getAll() as $name => $values) {
                            self::setHeader($headers, (string)$name, implode(', ', array_map('strval', (array)$values)));
                        }
                    } elseif (is_array($value)) {
                        foreach ($value as $name => $v) {
                            if ($v !== null) {
                                self::setHeader($headers, (string)$name, is_array($v)
                                    ? implode(', ', array_map(fn($x) => self::headerValue($x), $v)) : self::headerValue($v));
                            }
                        }
                    }
                    break;
                case ExchangeMethod::BIND_COOKIE:
                    if ($value !== null) {
                        $cookies[] = rawurlencode($b['name']) . '=' . rawurlencode(self::headerValue($value));
                    }
                    break;
                case ExchangeMethod::BIND_BODY:
                    if ($value !== null) {
                        $hasBody = true;
                        $body = $value;
                    }
                    break;
                case ExchangeMethod::BIND_CANCEL:
                    $cancel = $value instanceof CancellationToken ? $value : null;
                    break;
                case ExchangeMethod::BIND_CALLBACK:
                    $onItem = $value === null ? null : Closure::fromCallable($value);
                    break;
                case ExchangeMethod::BIND_DECODER:
                    $decoder = $value instanceof StreamDecoder ? $value : null;
                    break;
            }
        }
        if ($cookies !== []) {
            self::setHeader($headers, 'Cookie', implode('; ', $cookies));
        }

        $payload = null;
        if ($form !== []) {
            $payload = http_build_query($form, '', '&', PHP_QUERY_RFC1738);
            self::setHeader($headers, 'Content-Type', 'application/x-www-form-urlencoded');
        } elseif ($hasBody) {
            [$payload, $contentType] = $this->encodeBody($m, $body);
            self::setHeader($headers, 'Content-Type', $contentType);
        }

        $base = $this->definition->absoluteBase ?? $group->baseUrl;
        $url = RestTemplate::appendQuery(
            $base . RestTemplate::expandUri($m->template === '' ? '' : '/' . ltrim($m->template, '/'), $pathVars),
            $query
        );
        return [new ClientRequest($m->httpMethod, $url, $headers, $payload, $m), $cancel, $onItem, $decoder];
    }

    /** @return array{0: string, 1: string} body bytes and Content-Type */
    private function encodeBody(ExchangeMethod $m, mixed $body): array {
        if (is_string($body)) {
            return [$body, $m->contentType ?? 'text/plain; charset=utf-8'];
        }
        $value = JsonValueCodec::toJson($body, static fn(int $kind, string $what) => match ($kind) {
            JsonValueCodec::FAIL_TOO_DEEP => new WinterUnexpectedValueException('request body is ' . $what)
                ->withWinterErrorCode(HttpClError::REQUEST_BODY_NOT_ENCODABLE),
            default => new WinterUnexpectedValueException('request body ' . $what)
                ->withWinterErrorCode(HttpClError::REQUEST_BODY_NOT_ENCODABLE),
        });
        $contentType = $m->contentType ?? 'application/json';
        if (stripos($contentType, 'application/x-www-form-urlencoded') === 0) {
            if (!is_array($value) && !$value instanceof \stdClass) {
                throw new RestClientException('Form body of ' . $m->shortKey() . ' must be an array or an object')
                    ->withWinterErrorCode(HttpClError::REQUEST_BODY_NOT_ENCODABLE);
            }
            return [http_build_query(self::formValues((array)$value), '', '&', PHP_QUERY_RFC1738), $contentType];
        }
        try {
            return [json_encode($value, self::JSON_FLAGS), $contentType];
        } catch (\JsonException) {
            throw new RestClientException('Could not JSON-encode the request body of ' . $m->shortKey())
                ->withWinterErrorCode(HttpClError::REQUEST_BODY_NOT_ENCODABLE);
        }
    }

    private static function formValues(array $values): array {
        foreach ($values as $k => $v) {
            if (is_bool($v)) {
                $values[$k] = $v ? 'true' : 'false';
            } elseif (is_array($v)) {
                $values[$k] = self::formValues($v);
            }
        }
        return $values;
    }

    /** @param array<string, string> $headers */
    private static function setHeader(array &$headers, string $name, string $value): void {
        foreach (array_keys($headers) as $existing) {
            if (strcasecmp((string)$existing, $name) === 0) {
                unset($headers[$existing]);
            }
        }
        if (strpbrk($name, "\r\n") !== false || strpbrk($value, "\r\n") !== false) {
            throw new RestClientException('Invalid header: header names and values must not contain CR/LF');
        }
        $headers[$name] = $value;
    }

    private static function scalar(mixed $value): string|int|float|bool {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        return is_scalar($value) ? $value : (string)$value;
    }

    private static function headerValue(mixed $value): string {
        $v = self::scalar($value);
        return is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
    }

    private static function queryValue(mixed $value): mixed {
        if (is_array($value)) {
            return array_map(fn($v) => self::queryValue($v), $value);
        }
        $v = self::scalar($value);
        return is_bool($v) ? ($v ? 'true' : 'false') : $v;
    }
}
