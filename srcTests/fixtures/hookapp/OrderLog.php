<?php

declare(strict_types=1);

namespace winterBootTests\fixtures\hookapp;

use dev\winterframework\core\web\HandlerInterceptor;
use dev\winterframework\web\http\HttpRequest;
use dev\winterframework\web\http\ResponseEntity;
use Throwable;

/** Appends its name to a shared log on every preHandle. */
final class OrderLog implements HandlerInterceptor {
    /** @var string[] */
    public static array $log = [];

    public function __construct(private string $name) {
    }

    public function preHandle(HttpRequest $request, ResponseEntity $response): bool {
        self::$log[] = $this->name;
        return true;
    }

    public function postHandle(HttpRequest $request, ResponseEntity $response): void {
    }

    public function afterCompletion(HttpRequest $request, ResponseEntity $response, ?Throwable $ex = null): void {
    }
}
