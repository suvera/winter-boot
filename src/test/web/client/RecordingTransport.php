<?php
declare(strict_types=1);

namespace dev\winterframework\test\web\client;

use dev\winterframework\exception\builtin\WinterLogicException;
use dev\winterframework\exception\code\HttpClError;
use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestClientTransport;
use dev\winterframework\web\client\RestTemplate;
use dev\winterframework\web\client\StreamingRestClientTransport;
use dev\winterframework\web\client\StreamRequest;

/**
 * A fake transport for tests (2.4+): answers with queued responses in order
 * and records every request as sent (method, URL, headers, body). A call with
 * no queued response throws a LogicException naming the method and the URL
 * without its query. Never opens a connection; needs no coroutine.
 */
final class RecordingTransport implements RestClientTransport, StreamingRestClientTransport {
    /** @var list<array{status: int, headers: array<string, string[]>, body: string|list<string>|\Throwable}> */
    private array $queue = [];
    /** @var RecordedRequest[] */
    private array $requests = [];

    /** @param array<string, string|string[]> $headers */
    public function respond(int $status, string $body = '', array $headers = []): self {
        $this->queue[] = ['status' => $status, 'headers' => self::headers($headers), 'body' => $body];
        return $this;
    }

    /** @param array<string, string|string[]> $headers */
    public function respondJson(int $status, mixed $data, array $headers = []): self {
        return $this->respond($status, (string)json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $headers + ['Content-Type' => 'application/json']);
    }

    /**
     * A streamed answer: each chunk is delivered separately to a streaming call
     * (a non-streaming call gets them joined).
     *
     * @param list<string> $chunks
     * @param array<string, string|string[]> $headers
     */
    public function respondStream(int $status, array $chunks, array $headers = []): self {
        $this->queue[] = ['status' => $status, 'headers' => self::headers($headers), 'body' => array_values($chunks)];
        return $this;
    }

    /** The next call fails with this exception (a transport failure or timeout). */
    public function fail(\Throwable $e): self {
        $this->queue[] = ['status' => 0, 'headers' => [], 'body' => $e];
        return $this;
    }

    /** @return RecordedRequest[] */
    public function getRequests(): array {
        return $this->requests;
    }

    public function lastRequest(): ?RecordedRequest {
        return $this->requests === [] ? null : $this->requests[count($this->requests) - 1];
    }

    public function remaining(): int {
        return count($this->queue);
    }

    public function request(string $method, string $url, array $headers, ?string $body, float $timeout, float $connectTimeout): array {
        $next = $this->next($method, $url, $headers, $body, false);
        $b = $next['body'];
        return ['status' => $next['status'], 'headers' => $next['headers'], 'body' => is_array($b) ? implode('', $b) : $b];
    }

    public function stream(StreamRequest $request, callable $onResponse, callable $onChunk): void {
        $next = $this->next($request->method, $request->url, $request->headers, $request->body, true);
        $onResponse($next['status'], $next['headers']);
        $chunks = is_array($next['body']) ? $next['body'] : ($next['body'] === '' ? [] : [$next['body']]);
        foreach ($chunks as $chunk) {
            if ($request->cancel?->isCancelled()) {
                return;
            }
            if ($onChunk($chunk) === false) {
                return;
            }
        }
    }

    /** @return array{status: int, headers: array<string, string[]>, body: string|list<string>} */
    private function next(string $method, string $url, array $headers, ?string $body, bool $streamed): array {
        $this->requests[] = new RecordedRequest($method, $url, $headers, $body, $streamed);
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new WinterLogicException('RecordingTransport: unexpected call ' . $method . ' '
                . RestTemplate::sanitizeUrl($url) . ' (no response queued)')
                ->withWinterErrorCode(HttpClError::TEST_UNEXPECTED_CALL);
        }
        if ($next['body'] instanceof \Throwable) {
            throw $next['body'];
        }
        return $next;
    }

    /** @return array<string, string[]> */
    private static function headers(array $headers): array {
        $out = [];
        foreach ($headers as $name => $value) {
            $out[(string)$name] = array_map('strval', (array)$value);
        }
        return $out;
    }
}
