<?php
declare(strict_types=1);

namespace winterBootTests\swoole;

use winterBootTests\fixtures\aiswooleapp\AiSwooleApp;
use winterBootTests\swoole\support\FixtureServer;

/**
 * winter.ai in a real two-worker server (doc 13 slice A1): the framework
 * AnthropicChatModel streams from a canned Messages API on the same server
 * through exchangeStream() on Swoole's coroutine socket, runs the tool
 * loop, and maps a provider 429 without retrying past maxRetries.
 */
class AiSwooleTest {

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testToolLoopOverRealProviderStreamOnTwoWorkerServer(): void {
        $port = FixtureServer::freePort();
        $yml = "    ai:\n        provider: anthropic\n        model: claude-opus-5-5\n        apiKey: sk-swoole\n"
            . "        baseUrl: http://127.0.0.1:$port/fake\n        maxRetries: 0\n        idleTimeout: 5\n";
        $s = new FixtureServer('', $yml, 2, AiSwooleApp::class, '/', $port);
        $s->start();
        try {
            for ($i = 0; $i < 6; $i++) {
                $r = $s->http('GET', '/ai/ping?q=hello');
                $body = json_decode($r['body'], true);
                $this->check($r['status'] === 200, 'status ' . $r['status'] . ' ' . $r['body'] . "\n" . $s->log());
                $this->check(($body['text'] ?? null) === 'pong: n=3 after 3 messages, thinking replayed', "request $i: " . $r['body']);
                $this->check($body['events'] === ['run.started', 'usage', 'tool.started', 'tool.finished', 'text.delta',
                    'usage', 'run.finished'], 'events ' . json_encode($body['events']));
            }
            // The docs example: an SSE producer binding #[McpTool]s by glob.
            $r = $s->http('GET', '/ai/sse?q=hello');
            $this->check($r['status'] === 200, 'sse status ' . $r['status'] . ' ' . $r['body'] . "\n" . $s->log());
            $this->check(str_contains($r['body'], "event: tool.finished\ndata: {\"callId\":\"tu_1\",\"tool\":\"ping.tool\",\"outcome\":\"ok\""),
                'tool ran in the producer: ' . $r['body']);
            $this->check(str_contains($r['body'], 'pong: \\"n=3\\" after 3 messages, thinking replayed'), 'answer: ' . $r['body']);
            $this->check(str_contains($r['body'], 'event: run.finished'), 'finished: ' . $r['body']);
            $r = $s->http('GET', '/ai/ping?q=fail');
            $body = json_decode($r['body'], true);
            $this->check(($body['status'] ?? null) === 'failed' && ($body['code'] ?? null) === 'rate_limited', 'mapped 429: ' . $r['body']);
            $this->check(!str_contains($s->log(), 'quota of app'), 'provider message logged');
            $this->check(!str_contains($s->log(), 'sk-swoole'), 'API key logged');
        } finally {
            $s->stop();
        }
    }
}
