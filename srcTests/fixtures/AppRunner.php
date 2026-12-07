<?php

declare(strict_types=1);

namespace winterBootTests\fixtures;

use dev\winterframework\core\app\WinterWebApplication;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;

/**
 * Boots any fixture app like WinterWebApplication (real modules and boot),
 * then dispatches test requests in-process as ordinary (not internal)
 * requests with a chosen remote address. Started by boot-app.php.
 */
class AppRunner extends WinterWebApplication {
    /** @var array<int, array{method: string, uri: string, headers?: array, body?: string, ip?: string}> */
    public static array $requests = [];
    public static array $results = [];
    /** @var string[] appended to by fixtures (interceptor events etc.) */
    public static array $events = [];
    public const HEADERS = ['Retry-After', 'RateLimit', 'RateLimit-Policy', 'Content-Type', 'Content-Language', 'Vary'];

    /**
     * Load-shedding tests: a served history of 4 requests of 50 ms in one
     * 100 ms bucket (estimate 2 in flight), CPU at 1000 permille, and
     * $inFlight requests left running, so the next request is shed.
     */
    private static function primeShedding(\dev\winterframework\core\context\ApplicationContext $ctx, int $inFlight): void {
        $s = \dev\winterframework\resilience\shedding\LoadShedder::of($ctx);
        for ($i = 0; $i < 4; $i++) {
            $s->leave($s->enter() - 50);
        }
        usleep(120_000);
        $s->publishCpu(1000, (int)(microtime(true) * 1000));
        for ($i = 0; $i < $inFlight; $i++) {
            $s->enter();
        }
    }

    protected function serveRequest(): void {
        foreach (self::$requests as $r) {
            self::$events = [];
            if (isset($r['primeShedding'])) {
                self::primeShedding($this->applicationContext, (int)$r['primeShedding']);
                continue;
            }
            $req = new class($r) extends HttpRequest {
                /** @noinspection PhpMissingParentConstructorInspection */
                public function __construct(array $r) {
                    $this->headers = new HttpHeaders();
                    foreach ($r['headers'] ?? [] as $k => $v) {
                        $this->headers->add($k, $v);
                    }
                    $this->method = $r['method'];
                    $parts = explode('?', $r['uri'], 2);
                    $this->uri = $parts[0];
                    $query = [];
                    parse_str($parts[1] ?? '', $query);
                    $this->body = $r['body'] ?? '';
                    $this->contentType = ($r['body'] ?? '') === '' ? '' : 'application/json';
                    if ($this->contentType !== '') {
                        $this->headers->set('Content-Type', $this->contentType);
                    }
                    $this->queryParams = $query;
                    $this->postParams = [];
                    $this->cookies = [];
                    $this->files = [];
                    $this->remoteAddr = $r['ip'] ?? '10.9.9.9';
                }

                public function exitsAfterResponse(): bool {
                    return false;
                }
            };
            $res = new ResponseEntity();
            $res->setOutputStream(new BufferedHttpOutputStream());
            $this->webContext->getDispatcher()->dispatch($req, $res);
            $raw = $res->getOutputStream()->getContents();
            $headers = [];
            foreach (self::HEADERS as $h) {
                $v = $res->getHeaders()->getFirst($h);
                if ($v !== null) {
                    $headers[$h] = $v;
                }
            }
            $decoded = json_decode($raw, true);
            self::$results[] = [
                'status' => $res->getStatus()->getValue(),
                'body' => $decoded ?? $raw,
                'headers' => $headers,
                'events' => self::$events,
            ];
        }
    }
}
