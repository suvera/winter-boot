<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\core\app\WinterWebApplication;
use dev\winterframework\io\stream\BufferedHttpOutputStream;
use dev\winterframework\web\http\HttpHeaders;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\InternalHttpRequest;
use dev\winterframework\web\http\ResponseEntity;

/** Boots like WinterWebApplication (real loadModules → runBootApp), then dispatches test requests in-process. */
class HookRunner extends WinterWebApplication {
    /** @var array<int, array{0: string, 1: string, 2: array, 3: string}> method, uri, headers, body */
    public static array $requests = [];
    public static array $results = [];

    protected function serveRequest(): void {
        $outer = new class extends HttpRequest {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct() {
                $this->headers = new HttpHeaders();
                $this->method = 'GET';
                $this->uri = '/';
                $this->body = '';
                $this->queryParams = [];
                $this->postParams = [];
                $this->cookies = [];
                $this->files = [];
            }

            public function exitsAfterResponse(): bool {
                return false;
            }
        };
        foreach (self::$requests as [$method, $uri, $headers, $body]) {
            OrderLog::$log = [];
            $h = new HttpHeaders();
            foreach ($headers as $k => $v) {
                $h->add($k, $v);
            }
            $req = new InternalHttpRequest($outer, $method, $uri, [], [], $body,
                $body === '' ? '' : 'application/json', $h);
            $res = new ResponseEntity();
            $res->setOutputStream(new BufferedHttpOutputStream());
            $this->webContext->getDispatcher()->dispatch($req, $res);
            self::$results[] = [
                'status' => $res->getStatus()->getValue(),
                'body' => json_decode($res->getOutputStream()->getContents(), true),
                'order' => OrderLog::$log,
            ];
        }
    }
}
