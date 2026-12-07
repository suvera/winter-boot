<?php
declare(strict_types=1);

namespace winterBootTests\Support;

use dev\winterframework\web\client\RestClientException;
use dev\winterframework\web\client\RestClientTransport;
use dev\winterframework\web\client\StreamingRestClientTransport;
use dev\winterframework\web\client\StreamRequest;

/**
 * Streaming transport for tests: each call plays the next scripted
 * response, cut into $chunk-byte pieces (so events and UTF-8 sequences
 * split anywhere), optionally failing before the status or after the body.
 */
final class ScriptedStreamTransport implements RestClientTransport, StreamingRestClientTransport {
    /** @var list<StreamRequest> */
    public array $requests = [];

    /** @param list<array{status?: int, headers?: array, body?: string, chunk?: int, before?: \Throwable, after?: \Throwable}> $responses */
    public function __construct(private array $responses) {
    }

    public function stream(StreamRequest $request, callable $onResponse, callable $onChunk): void {
        $this->requests[] = $request;
        $r = array_shift($this->responses) ?? throw new RestClientException('no scripted response');
        if (isset($r['before'])) {
            throw $r['before'];
        }
        $onResponse($r['status'] ?? 200, $r['headers'] ?? ['Content-Type' => ['text/event-stream']]);
        $body = $r['body'] ?? '';
        $size = max(1, $r['chunk'] ?? 7);
        for ($i = 0; $i < strlen($body); $i += $size) {
            if ($onChunk(substr($body, $i, $size)) === false) {
                return;
            }
        }
        if (isset($r['after'])) {
            throw $r['after'];
        }
    }

    public function request(string $method, string $url, array $headers, ?string $body, float $timeout, float $connectTimeout): array {
        throw new RestClientException('not used');
    }

    public function body(int $i): array {
        return json_decode((string)$this->requests[$i]->body, true);
    }
}
