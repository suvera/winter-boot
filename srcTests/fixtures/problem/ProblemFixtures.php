<?php

declare(strict_types=1);

namespace winterBootTests\Fixtures\Problem;

use dev\winterframework\exception\HttpRestException;
use dev\winterframework\stereotype\JsonProperty;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\GetMapping;
use dev\winterframework\stereotype\web\PathVariable;
use dev\winterframework\stereotype\web\PostMapping;
use dev\winterframework\stereotype\web\PutMapping;
use dev\winterframework\stereotype\web\RequestBody;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\MediaType;

class PBody {
    #[JsonProperty(required: true)]
    public string $name;
}

/** Routes for the error-format tests; works on 2.3 code too (golden capture). */
#[RestController]
class PController {
    #[GetMapping(path: '/pd/items/{id}')]
    public function item(#[PathVariable] int $id): array {
        return ['id' => $id];
    }

    #[PutMapping(path: '/pd/items/{id}')]
    public function putItem(#[PathVariable] int $id): array {
        return ['put' => $id];
    }

    #[GetMapping(path: '/pd/q')]
    public function query(#[RequestParam] int $n): array {
        return ['n' => $n];
    }

    #[PostMapping(path: '/pd/body')]
    public function body(#[RequestBody] PBody $b): array {
        return ['name' => $b->name];
    }

    #[PostMapping(path: '/pd/xml', consumes: [MediaType::APPLICATION_XML])]
    public function xml(#[RequestBody] string $raw): array {
        return ['len' => strlen($raw)];
    }

    #[GetMapping(path: '/pd/missing')]
    public function missing(string $nobody): array {
        return [];
    }

    #[GetMapping(path: '/pd/rest4')]
    public function rest4(): array {
        HttpStatus::init();
        throw new HttpRestException(HttpStatus::$CONFLICT, "Order App\\Foo\\Bar\x07 exists");
    }

    #[GetMapping(path: '/pd/rest5')]
    public function rest5(): array {
        HttpStatus::init();
        throw new HttpRestException(HttpStatus::$SERVICE_UNAVAILABLE, 'db host 10.0.0.7 down');
    }

    #[GetMapping(path: '/pd/boom')]
    public function boom(): array {
        throw new \RuntimeException('secret internal state');
    }
}
