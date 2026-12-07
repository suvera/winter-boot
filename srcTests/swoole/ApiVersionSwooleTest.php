<?php

declare(strict_types=1);

namespace winterBootTests\swoole;

use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use winterBootTests\swoole\support\FixtureServer;

/**
 * API versioning under real Swoole concurrency (doc 10 §8): the resolved
 * version lives on the request only, so interleaved v1 and v2 requests in
 * one worker never see each other's version or deprecation headers.
 */
class ApiVersionSwooleTest {

    private const APP = 'winterBootTests\\fixtures\\versionapp\\VersionApp';

    private function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \Exception($message);
        }
    }

    public function testConcurrentDifferentVersionsRouteCorrectly(): void {
        $yaml = <<<YML
    web:
        apiVersion:
            use:
                header: API-Version
            supportedVersions: ["1.0", "2.0"]
            deprecations:
                - version: "1.0"
                  sunset: "2027-01-31T00:00:00Z"
YML;
        $s = (new FixtureServer('        hook_flags: SWOOLE_HOOK_ALL', $yaml, 1, self::APP))->start();
        try {
            $results = [];
            Coroutine\run(function () use ($s, &$results): void {
                $wg = new Coroutine\WaitGroup();
                for ($i = 1; $i <= 100; $i++) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $i, &$results, $wg): void {
                        try {
                            $c = new Client('127.0.0.1', $s->port);
                            $c->set(['timeout' => 10]);
                            $c->setHeaders(['API-Version' => $i % 2 === 0 ? '2.0' : '1.0']);
                            $c->get('/avs/orders/' . $i);
                            $results[$i] = [$c->statusCode, $c->headers ?? [], json_decode((string)$c->body, true)];
                            $c->close();
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait(30);
            });
            $this->check(count($results) === 100, 'all 100 answered: ' . count($results) . "\n" . $s->log());
            foreach ($results as $i => [$status, $headers, $body]) {
                $v2 = $i % 2 === 0;
                $this->check($status === 200, "request $i: status $status\n" . $s->log());
                $this->check(($body['h'] ?? null) === ($v2 ? 'v2' : 'v1'), "request $i: " . json_encode($body));
                $this->check(($body['id'] ?? null) === $i, "request $i: id " . json_encode($body));
                $this->check(($body['v'] ?? null) === ($v2 ? '2.0.0' : '1.0.0'), "request $i: version " . json_encode($body));
                $this->check(isset($headers['sunset']) === !$v2, "request $i: Sunset only on v1 " . json_encode($headers));
                $this->check(($headers['vary'] ?? '') === 'API-Version', "request $i: Vary " . json_encode($headers));
            }
        } finally {
            $s->stop();
        }
    }

    /** withApiVersion() clones of one shared template, used by concurrent coroutines, each send their own version. */
    public function testRestTemplateWithApiVersionConcurrent(): void {
        $yaml = <<<YML
    web:
        apiVersion:
            use:
                header: API-Version
            supportedVersions: ["1.0", "2.0"]
YML;
        $s = (new FixtureServer('        hook_flags: SWOOLE_HOOK_ALL', $yaml, 1, self::APP))->start();
        try {
            $shared = new \dev\winterframework\web\client\RestTemplate();
            $shared->setApiVersionInserter(\dev\winterframework\web\client\ApiVersionInserter::header('API-Version'));
            $results = [];
            Coroutine\run(function () use ($s, $shared, &$results): void {
                $wg = new Coroutine\WaitGroup();
                for ($i = 1; $i <= 20; $i++) {
                    $wg->add();
                    Coroutine::create(function () use ($s, $shared, $i, &$results, $wg): void {
                        try {
                            $results[$i] = $shared->withApiVersion($i % 2 === 0 ? '2' : '1')
                                ->getForObject('http://127.0.0.1:' . $s->port . '/avs/orders/' . $i);
                        } finally {
                            $wg->done();
                        }
                    });
                }
                $wg->wait(30);
            });
            $this->check(count($results) === 20, 'all 20 answered: ' . count($results) . "\n" . $s->log());
            foreach ($results as $i => $body) {
                $this->check(($body['h'] ?? null) === ($i % 2 === 0 ? 'v2' : 'v1'), "call $i: " . json_encode($body));
            }
            $this->check($shared->getApiVersionInserter()->getVersion() === null, 'the shared template is unchanged');
        } finally {
            $s->stop();
        }
    }
}
