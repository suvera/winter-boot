<?php

declare(strict_types=1);

namespace dev\winterframework\web\client;

use dev\winterframework\web\client\stream\HttpStreamClient;

/**
 * Default {@see RestClientTransport}: picks the HTTP engine at runtime.
 *
 *  - Inside a Swoole coroutine it uses the coroutine HTTP client (non-blocking
 *    within the worker; a blocking engine would stall the whole worker).
 *    URL handling there is ported from the classic coroutine client pattern:
 *    explicit SSL/port defaulting, path/query splitting, errCode/errMsg
 *    mapping and close() in a finally block.
 *  - Otherwise cURL when the extension is available (normal CLI case).
 *  - Plain PHP streams as a last resort, so the client works everywhere.
 *
 * The engine choice is a private runtime detail: no engine name appears in
 * any public class or method, so callers (and future refactors) never depend
 * on which one is underneath.
 *
 * Streaming ({@see stream()}, used by {@see RestTemplate::exchangeStream()})
 * runs its own HTTP/1.1 exchange over Swoole's coroutine socket inside a
 * coroutine (non-blocking whatever the app's hook_flags, curl included) and
 * over PHP stream sockets elsewhere, so the status is known before the first
 * body byte and the read timeout is the idle time between reads.
 */
class DefaultRestClientTransport implements RestClientTransport, StreamingRestClientTransport {
    /**
     * @param string|false|null $proxy explicit proxy url, false to disable
     *   proxying, null (default) to leave transport defaults untouched.
     *   Honoured by the cURL and stream engines and by streaming calls
     *   (`http://[user:pass@]host:port`; https goes through a CONNECT
     *   tunnel). 2.4+: request() inside a coroutine with a proxy set runs
     *   over the streaming client, since Swoole's coroutine HTTP client is
     *   never given the proxy (before, such calls bypassed it).
     * @param string|null $caFile PEM bundle to verify TLS peers against
     *   instead of the system CAs (streaming calls).
     */
    public function __construct(
        private bool $sslVerification = true,
        private string|false|null $proxy = null,
        private ?string $caFile = null
    ) {
    }

    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ): array {
        $parts = self::validate($url, $headers);

        if ($this->useCoroutineClient()) {
            if (is_string($this->proxy) && $this->proxy !== '') {
                return $this->requestViaProxiedStream($method, $url, $parts, $headers, $body, $timeout, $connectTimeout);
            }
            return $this->requestViaCoroutine($method, $parts, $headers, $body, $timeout, $connectTimeout);
        }

        if (function_exists('curl_init')) {
            return $this->requestViaCurl($method, $url, $headers, $body, $timeout, $connectTimeout);
        }

        return $this->requestViaStream($method, $url, $headers, $body, $timeout, $connectTimeout);
    }

    public function stream(StreamRequest $request, callable $onResponse, callable $onChunk): void {
        $parts = self::validate($request->url, $request->headers);
        $client = new HttpStreamClient(
            HttpStreamClient::defaultSocket(),
            $this->sslVerification,
            $this->caFile,
            is_string($this->proxy) && $this->proxy !== '' ? $this->proxy : null
        );
        $client->execute(
            $request->method,
            $request->url,
            $parts,
            $request->headers,
            $request->body,
            $request->idleTimeout,
            $request->connectTimeout,
            $onResponse,
            $onChunk,
            $request->cancel
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed> parse_url() parts of a valid http(s) url
     */
    private static function validate(string $url, array $headers): array {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host']) || $parts['host'] === '') {
            throw new RestClientException(
                'Invalid request url: ' . RestTemplate::sanitizeUrl($url)
            );
        }
        // Only http(s): file://, gopher://, php:// ... would turn a URL taken
        // from input into local file reads or SSRF against internal services.
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new RestClientException(
                'Unsupported url scheme (only http/https): ' . RestTemplate::sanitizeUrl($url)
            );
        }
        foreach ($headers as $name => $value) {
            self::assertNoCrlf((string)$name, (string)$value);
        }
        return $parts;
    }

    private static function assertNoCrlf(string $name, string $value): void {
        if (str_contains($name, "\r") || str_contains($name, "\n")
            || str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new RestClientException('Invalid header: header names and values must not contain CR/LF');
        }
    }

    private function useCoroutineClient(): bool {
        return extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine\Http\Client::class)
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0;
    }

    /**
     * A buffered request over {@see HttpStreamClient}, which speaks to an
     * HTTP proxy (absolute-form for http, CONNECT for https) on Swoole's
     * coroutine socket. $timeout bounds the whole call, as on the other engines.
     *
     * @param array<string, mixed> $parts
     * @param array<string, string> $headers
     */
    private function requestViaProxiedStream(
        string $method,
        string $url,
        array $parts,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ): array {
        $total = $timeout > 0 ? $timeout : RestTemplate::DEFAULT_TIMEOUT;
        $deadline = microtime(true) + $total;
        $status = 0;
        $responseHeaders = [];
        $responseBody = '';
        $client = new HttpStreamClient(HttpStreamClient::defaultSocket(), $this->sslVerification, $this->caFile, $this->proxy);
        $client->execute(
            $method,
            $url,
            $parts,
            $headers,
            $body,
            $total,
            $connectTimeout,
            function (int $code, array $h) use (&$status, &$responseHeaders): void {
                $status = $code;
                $responseHeaders = $h;
            },
            function (string $chunk) use (&$responseBody, $deadline, $total, $method, $url): bool {
                if (microtime(true) > $deadline) {
                    throw new RestClientTimeoutException('Request timed out after ' . $total . 's for '
                        . strtoupper($method) . ' ' . RestTemplate::sanitizeUrl($url));
                }
                $responseBody .= $chunk;
                return true;
            }
        );
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    /** @param array<string, mixed> $parts */
    private function requestViaCoroutine(
        string $method,
        array $parts,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ): array {
        $ssl = strtolower((string)($parts['scheme'] ?? 'https')) === 'https';
        $host = (string)$parts['host'];
        $port = (int)($parts['port'] ?? ($ssl ? 443 : 80));

        $path = (string)($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (!empty($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $client = new \Swoole\Coroutine\Http\Client($host, $port, $ssl);
        try {
            $client->set([
                'timeout' => $timeout > 0 ? $timeout : RestTemplate::DEFAULT_TIMEOUT,
                'connect_timeout' => $connectTimeout > 0
                    ? $connectTimeout : RestTemplate::DEFAULT_CONNECT_TIMEOUT,
                'ssl_verify_peer' => $this->sslVerification,
                'ssl_verify_host' => $this->sslVerification,
            ]);
            $client->setHeaders($headers);
            $client->setMethod(strtoupper($method));
            if ($body !== null && $body !== '') {
                $client->setData($body);
            }

            if (!$client->execute($path)) {
                $errMsg = $client->errMsg ?: 'HTTP request failed';
                throw new RestClientException($errMsg . ' (' . intval($client->errCode) . ')');
            }

            $responseHeaders = [];
            foreach ($client->headers ?? [] as $name => $value) {
                $responseHeaders[(string)$name] = is_array($value)
                    ? array_map('strval', $value) : [strval($value)];
            }

            return [
                'status' => intval($client->statusCode),
                'headers' => $responseHeaders,
                'body' => strval($client->body ?? ''),
            ];
        } finally {
            $client->close();
        }
    }

    /** @param array<string, string> $headers */
    private function requestViaCurl(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ): array {
        $ch = curl_init();
        if ($ch === false) {
            throw new RestClientException('Failed to initialise cURL');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_URL, $url);
        if (strtoupper($method) === 'HEAD') {
            // A HEAD response announces a Content-Length it never sends;
            // without NOBODY cURL waits for that body until the timeout.
            curl_setopt($ch, CURLOPT_NOBODY, true);
        } else {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int)ceil($timeout > 0 ? $timeout : RestTemplate::DEFAULT_TIMEOUT));
        curl_setopt(
            $ch,
            CURLOPT_CONNECTTIMEOUT,
            (int)ceil($connectTimeout > 0 ? $connectTimeout : RestTemplate::DEFAULT_CONNECT_TIMEOUT)
        );
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->sslVerification);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->sslVerification ? 2 : 0);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $line) use (&$responseHeaders): int {
            $len = strlen($line);
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $name = trim(substr($line, 0, $pos));
                $value = trim(substr($line, $pos + 1));
                if ($name !== '') {
                    $responseHeaders[$name][] = $value;
                }
            }
            return $len;
        });
        if (is_string($this->proxy)) {
            curl_setopt($ch, CURLOPT_PROXY, $this->proxy);
        } elseif ($this->proxy === false) {
            curl_setopt($ch, CURLOPT_PROXY, '');
        }
        if ($body !== null && $body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($ch);
        if ($responseBody === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RestClientException('HTTP request failed: ' . $err);
        }

        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string)$responseBody];
    }

    /** @param array<string, string> $headers */
    private function requestViaStream(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        float $connectTimeout
    ): array {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        // Streams expose a single timeout, so bound the whole call by the
        // larger of the two budgets.
        $effectiveTimeout = max(
            $timeout > 0 ? $timeout : RestTemplate::DEFAULT_TIMEOUT,
            $connectTimeout > 0 ? $connectTimeout : RestTemplate::DEFAULT_CONNECT_TIMEOUT
        );
        $httpOptions = [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headerLines),
            'content' => $body ?? '',
            'timeout' => $effectiveTimeout,
            'ignore_errors' => true,
            // 2.4+: never follow redirects (PHP's default follows up to 20
            // and re-sends every custom header, Authorization included, to
            // the new host); a 3xx is returned like the other engines do.
            'follow_location' => 0,
            'max_redirects' => 1,
        ];
        if (is_string($this->proxy)) {
            $httpOptions['proxy'] = $this->proxy;
            $httpOptions['request_fulluri'] = true;
        }

        $context = stream_context_create([
            'http' => $httpOptions,
            'ssl' => [
                'verify_peer' => $this->sslVerification,
                'verify_peer_name' => $this->sslVerification,
            ],
        ]);

        // Streams expose a single timeout: the connect timeout bounds dialling
        // and the overall budget is enforced per read by the wrapper.
        $responseBody = @file_get_contents($url, false, $context);
        if ($responseBody === false) {
            throw new RestClientException(
                'HTTP request failed for url: ' . RestTemplate::sanitizeUrl($url)
            );
        }

        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header ?? [] as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLine, $m)) {
                $status = (int)$m[1];
                continue;
            }
            $pos = strpos($headerLine, ':');
            if ($pos !== false) {
                $name = trim(substr($headerLine, 0, $pos));
                $value = trim(substr($headerLine, $pos + 1));
                if ($name !== '') {
                    $responseHeaders[$name][] = $value;
                }
            }
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string)$responseBody];
    }
}
